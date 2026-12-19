"""Time local model stages on synthetic arrays only. No biometric records are read."""
import argparse
import ctypes
import json
import math
import os
from pathlib import Path
import statistics
import sys
import time

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
import match_profile_face as matcher
import cv2
import numpy as np


def working_set_mib():
    if sys.platform == "win32":
        from ctypes import wintypes

        class Counters(ctypes.Structure):
            _fields_ = [("cb", wintypes.DWORD), ("faults", wintypes.DWORD)] + [
                (name, ctypes.c_size_t) for name in
                ("peak", "working", "peakpaged", "paged", "peaknonpaged", "nonpaged", "pagefile", "peakpagefile")
            ]

        counters = Counters()
        counters.cb = ctypes.sizeof(counters)
        ctypes.windll.kernel32.GetCurrentProcess.restype = ctypes.c_void_p
        get_memory = ctypes.windll.psapi.GetProcessMemoryInfo
        get_memory.argtypes = [ctypes.c_void_p, ctypes.c_void_p, wintypes.DWORD]
        if get_memory(ctypes.windll.kernel32.GetCurrentProcess(), ctypes.byref(counters), counters.cb):
            return round(counters.working / 1048576, 1)
    elif sys.platform.startswith("linux"):
        try:
            pages = int(Path("/proc/self/statm").read_text().split()[1])
            return round(pages * os.sysconf("SC_PAGE_SIZE") / 1048576, 1)
        except (OSError, ValueError, IndexError):
            pass
    return None


def measure(fn, count):
    elapsed = []
    cpu = time.process_time()
    for _ in range(count):
        start = time.perf_counter()
        fn()
        elapsed.append((time.perf_counter() - start) * 1000)
    return {"n": count, "median_ms": round(statistics.median(elapsed), 2),
            "p95_ms": round(sorted(elapsed)[math.ceil(count * .95) - 1], 2),
            "cpu_ms": round((time.process_time() - cpu) * 1000, 1)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("models", type=Path, help="Directory containing the three configured ONNX models")
    parser.add_argument("--runs", type=int, default=30)
    parser.add_argument("--calibrate", action="store_true", help="Also exercise the worker's synthetic CPU calibration")
    args = parser.parse_args()
    if args.runs < 1:
        parser.error("--runs must be positive")
    paths = [str(args.models / (name + ".onnx")) for name in ("yunet", "sface", "anti-spoof-mn3")]
    matcher.configure_threads()
    rng = np.random.default_rng(42)
    image = rng.integers(0, 256, (640, 640, 3), dtype=np.uint8)
    crop = rng.integers(0, 256, (112, 112, 3), dtype=np.uint8)
    pad_crop = rng.integers(0, 256, (128, 128, 3), dtype=np.uint8)
    a, b = rng.random((1, 128), dtype=np.float32), rng.random((1, 128), dtype=np.float32)
    report = {"scope": "synthetic stage timings, no camera or biometric records", "threads": cv2.getNumThreads(),
              "initial_rss_mib": working_set_mib()}

    def cold():
        runtime = matcher.MatcherRuntime()
        runtime.detector(paths[0])
        runtime.recognizer(paths[1])
        runtime.pad(paths[2])
        runtime.unload()

    report["cold_model_load"] = measure(cold, 7)
    runtime = matcher.MatcherRuntime()
    detector, state = runtime.detector(paths[0])
    recognizer = runtime.recognizer(paths[1])
    pad = runtime.pad(paths[2])
    report["loaded_rss_mib"] = working_set_mib()
    detection = lambda: matcher._detect_at_scale(image, detector, 1, 640, 640, state)
    quality = lambda: matcher.scale_invariant_blur_variance(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY))
    liveness = lambda: matcher._score_pad_crop(pad_crop, pad)
    embedding = lambda: recognizer.feature(matcher.normalize_face_lighting(crop))
    compare = lambda: recognizer.match(a, b, cv2.FaceRecognizerSF_FR_COSINE)
    for name, fn in (("detection_640", detection), ("quality", quality), ("liveness_pad", liveness),
                     ("embedding", embedding), ("vector_compare", compare)):
        report[name] = measure(fn, args.runs)
    report["synthetic_stage_total"] = measure(lambda: (detection(), quality(), liveness(), embedding(), compare()),
                                               max(1, args.runs // 2))
    report["final_rss_mib"] = working_set_mib()
    if args.calibrate:
        report["cpu_calibration"] = runtime.tune_cpu(*paths)
        report["post_calibration_total"] = measure(lambda: (detection(), quality(), liveness(), embedding(), compare()),
                                                   max(1, args.runs // 2))
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
