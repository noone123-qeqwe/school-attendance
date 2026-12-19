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


def benchmark_drawn_face(detector, state, recognizer, pad, count):
    """Time actual model stages on a drawing, without claiming live recognition."""
    from synthetic_face_fixture import render_face

    image = render_face()
    ok, encoded = cv2.imencode(".png", image)
    if not ok:
        raise RuntimeError("Unable to encode the synthetic drawing")
    source = encoded.tobytes()
    _, _, crop, aligned, _, _ = matcher._frontal_frame(source, detector, recognizer, state)
    reference = matcher._face_embedding(recognizer, aligned).copy()
    pad_score = matcher._score_pad_crop(crop, pad)

    def all_stages():
        _, _, frame_crop, frame_aligned, _, _ = matcher._frontal_frame(source, detector, recognizer, state)
        matcher._score_pad_crop(frame_crop, pad)
        feature = matcher._face_embedding(recognizer, frame_aligned)
        matcher.best_reference_score([reference], feature, recognizer)

    return {
        "scope": "Generated drawing, isolated stages only; no live verification or accuracy claim",
        "threads": cv2.getNumThreads(), "pad_rejected": bool(pad_score < .90),
        "detection": measure(lambda: matcher.detect_primary_face(image, detector, "LIVE", size_state=state), count),
        "frame_quality_and_alignment": measure(lambda: matcher._frontal_frame(source, detector, recognizer, state), count),
        "liveness_pad": measure(lambda: matcher._score_pad_crop(crop, pad), count),
        "embedding": measure(lambda: matcher._face_embedding(recognizer, aligned), count),
        "comparison": measure(lambda: matcher.best_reference_score([reference], reference, recognizer), count),
        "one_frame_all_stages": measure(all_stages, count),
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("models", type=Path, help="Directory containing the three configured ONNX models")
    parser.add_argument("--runs", type=int, default=30)
    parser.add_argument("--calibrate", action="store_true", help="Also exercise the worker's synthetic CPU calibration")
    parser.add_argument("--drawn-face", action="store_true", help="Also measure real model stages on a generated drawing")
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
    if args.drawn_face:
        report["drawn_face"] = benchmark_drawn_face(detector, state, recognizer, pad, args.runs)
    if args.calibrate:
        report["cpu_calibration"] = runtime.tune_cpu(*paths)
        report["post_calibration_total"] = measure(lambda: (detection(), quality(), liveness(), embedding(), compare()),
                                                   max(1, args.runs // 2))
        if args.drawn_face:
            report["drawn_face_after_calibration"] = benchmark_drawn_face(detector, state, recognizer, pad, args.runs)
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
