"""Evaluate approved local frontal sequences through the production matcher.

Only aggregate counts and timings are printed. No templates or images are saved.
"""
import argparse
import json
import math
from pathlib import Path
import statistics
import sys
import time

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
import match_profile_face as matcher


LABELS = ("genuine", "impostor", "spoof")


def load_cases(manifest):
    data = json.loads(manifest.read_text(encoding="utf-8"))
    if not isinstance(data, list) or not data:
        raise ValueError("Manifest must be a nonempty array")
    cases = []
    for item in data:
        if not isinstance(item, dict) or item.get("label") not in LABELS:
            raise ValueError("Each case needs a genuine, impostor or spoof label")
        refs, frames = item.get("references"), item.get("frames")
        if not isinstance(refs, list) or not 1 <= len(refs) <= 3:
            raise ValueError("Each case needs one to three reference images")
        if not isinstance(frames, list) or len(frames) != matcher._FRONTAL_COUNT:
            raise ValueError("Each case needs a five-frame frontal sequence")
        def resolve(paths):
            if not all(isinstance(p, str) and p for p in paths):
                raise ValueError("Image paths must be strings")
            result = [(manifest.parent / p).resolve() for p in paths]
            if not all(p.is_file() for p in result):
                raise ValueError("A fixture image is missing")
            return [str(p) for p in result]
        cases.append((item["label"], resolve(refs), resolve(frames)))
    if {case[0] for case in cases} != set(LABELS):
        raise ValueError("Include genuine, impostor and spoof cases")
    return cases


def expected_result(label, result):
    if label == "genuine":
        return result.get("match") is True and result.get("liveness_passed") is True
    if label == "impostor":
        return (result.get("match") is False and result.get("liveness_passed") is True
                and result.get("code") in ("BIOMETRIC_MISMATCH", "IDENTITY_UNCERTAIN"))
    # A missing face, bad image or unavailable model is inconclusive for spoofing.
    return result.get("match") is False and result.get("code") in ("LIVENESS_FAILED", "LIVENESS_UNCERTAIN")


def evaluate(cases, models, threshold, pad_threshold):
    report = {label: {"cases": 0, "expected_baseline": 0, "expected_two_threads": 0,
                      "decision_differences": 0, "unsafe_accepts": 0} for label in LABELS}
    timings = {1: [], 2: []}
    previous = matcher.cv2.getNumThreads()
    runtimes = {n: matcher.MatcherRuntime() for n in (1, 2)}
    try:
        for label, refs, frames in cases:
            request = dict(mode="attendance", poses=["front"] * matcher._FRONTAL_COUNT,
                           reference_paths=refs, frame_paths=frames, threshold=threshold,
                           pad_threshold=pad_threshold, **models)
            results = []
            for threads in (1, 2):
                matcher.cv2.setNumThreads(threads)
                start = time.perf_counter()
                result, status = matcher.handle_request(request, runtimes[threads])
                timings[threads].append((time.perf_counter() - start) * 1000)
                results.append(result if status == 0 else {"code": "MATCHER_UNAVAILABLE"})
            row = report[label]
            row["cases"] += 1
            row["expected_baseline"] += int(expected_result(label, results[0]))
            row["expected_two_threads"] += int(expected_result(label, results[1]))
            row["unsafe_accepts"] += sum(r.get("match") is True for r in results) if label != "genuine" else 0
            fields = ("match", "code", "liveness_passed", "frame_consistent", "frame_count", "similarity")
            row["decision_differences"] += int(any(results[0].get(k) != results[1].get(k) for k in fields))
    finally:
        for runtime in runtimes.values():
            runtime.unload()
        matcher.cv2.setNumThreads(previous)
    latency = {}
    for threads, values in timings.items():
        ordered = sorted(values)
        latency[str(threads)] = {"median_ms": round(statistics.median(values), 2),
                                 "p95_ms": round(ordered[math.ceil(.95 * len(values)) - 1], 2)}
    passed = all(r["cases"] == r["expected_baseline"] == r["expected_two_threads"]
                 and not r["decision_differences"] and not r["unsafe_accepts"] for r in report.values())
    return {"passed": passed, "counts": report, "latency": latency,
            "scope": "Local frontal sequence comparison, includes model startup"}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    parser.add_argument("--models", type=Path, required=True)
    parser.add_argument("--threshold", type=float, required=True, help="Exact deployed match threshold")
    parser.add_argument("--pad-threshold", type=float, required=True, help="Exact deployed PAD threshold")
    args = parser.parse_args()
    if not 0 < args.threshold <= 1 or not .5 < args.pad_threshold <= 1:
        parser.error("Invalid thresholds")
    models = {key: str((args.models / name).resolve()) for key, name in (
        ("detector_model", "yunet.onnx"), ("recognizer_model", "sface.onnx"),
        ("pad_model", "anti-spoof-mn3.onnx"))}
    if not all(Path(path).is_file() for path in models.values()):
        parser.error("Required model files are missing")
    try:
        cases = load_cases(args.manifest.resolve())
        report = evaluate(cases, models, args.threshold, args.pad_threshold)
    except (OSError, ValueError, TypeError, KeyError):
        parser.error("Invalid manifest or local fixture data")
    print(json.dumps(report, indent=2))
    return 0 if report["passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
