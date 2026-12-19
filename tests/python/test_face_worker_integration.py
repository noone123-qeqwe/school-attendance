"""Exercise the Unix worker with generated inputs when test models are available."""
import base64
import contextlib
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import time
import unittest

from scripts import match_profile_face as matcher


MODEL_DIR = os.environ.get("FACE_TEST_MODEL_DIR")
WORKER = Path(__file__).resolve().parents[2] / "scripts" / "match_profile_face.py"


@unittest.skipUnless(MODEL_DIR and hasattr(socket, "AF_UNIX") and matcher.np is not None,
                     "Requires Unix sockets, OpenCV, NumPy and FACE_TEST_MODEL_DIR")
class FaceWorkerIntegrationTests(unittest.TestCase):
    @contextlib.contextmanager
    def worker(self, threads):
        with tempfile.TemporaryDirectory(prefix="face-worker-") as directory:
            address = str(Path(directory) / "worker.sock")
            env = dict(os.environ, FACE_MATCH_THREADS=threads, OPENCV_LOG_LEVEL="ERROR",
                       OMP_NUM_THREADS="1", OPENBLAS_NUM_THREADS="1")
            process = subprocess.Popen([sys.executable, str(WORKER), "--serve", address],
                                       env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            try:
                deadline = time.monotonic() + 20
                while not Path(address).exists():
                    if process.poll() is not None:
                        self.fail("Face worker exited before listening")
                    if time.monotonic() > deadline:
                        self.fail("Face worker startup timed out")
                    time.sleep(.05)
                yield address
            finally:
                process.terminate()
                try:
                    process.wait(timeout=8)
                except subprocess.TimeoutExpired:
                    process.kill()
                    process.wait(timeout=5)

    def request(self, address, payload):
        with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as connection:
            connection.settimeout(30)
            connection.connect(address)
            connection.sendall((json.dumps(payload) + "\n").encode())
            connection.shutdown(socket.SHUT_WR)
            data = bytearray()
            while not data.endswith(b"\n"):
                chunk = connection.recv(65536)
                if not chunk:
                    break
                data.extend(chunk)
            return json.loads(data)

    def test_adaptive_worker_matches_single_thread_on_synthetic_rejections(self):
        models = Path(MODEL_DIR)
        rng = matcher.np.random.default_rng(42)
        noise = rng.integers(0, 256, (640, 640, 3), dtype=matcher.np.uint8)
        ok, jpeg = matcher.cv2.imencode(".jpg", noise)
        self.assertTrue(ok)
        payload = {
            "mode": "extract_samples", "poses": ["front"] * 5,
            "frames_by_index": {"0": base64.b64encode(jpeg.tobytes()).decode()},
            "threshold": .363, "pad_threshold": .90,
            "detector_model": str(models / "yunet.onnx"),
            "recognizer_model": str(models / "sface.onnx"),
            "pad_model": str(models / "anti-spoof-mn3.onnx"),
        }
        results = []
        for threads in ("1", "adaptive"):
            with self.worker(threads) as address:
                for _ in range(2):
                    results.append(self.request(address, payload))
                measured = self.request(address, dict(payload, _collect_stage_timings=True))
                stages = measured.pop("_stage_timings_ms")
                self.assertIn("detection", stages)
                self.assertIn("quality", stages)
                self.assertTrue(all(isinstance(ms, (int, float)) and ms >= 0 for ms in stages.values()))
                self.assertEqual(measured, results[-1])
                missing = dict(payload, pad_model=str(models / "missing.onnx"))
                self.assertFalse(self.request(address, missing).get("ok", True))
        self.assertTrue(all(result == results[0] for result in results))
        self.assertFalse(results[0].get("ok", True))
        self.assertEqual(results[0].get("code"), "LIVE_FACE_NOT_FOUND")


if __name__ == "__main__":
    unittest.main()
