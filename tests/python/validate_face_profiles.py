"""Evaluate approved local frontal sequences through the production matcher.

Only aggregate counts and timings are printed. No templates or images are saved.
"""
import argparse
import hashlib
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
    seen_cases = set()
    digests = {}
    provenance = {}

    def digest(path):
        if path not in digests:
            with open(path, "rb") as image:
                value = hashlib.sha256()
                for chunk in iter(lambda: image.read(1024 * 1024), b""):
                    value.update(chunk)
                digests[path] = value.digest()
        return digests[path]

    for item in data:
        if not isinstance(item, dict) or item.get("label") not in LABELS:
            raise ValueError("Each case needs a genuine, impostor or spoof label")
        refs, frames = item.get("references"), item.get("frames")
        labels = [item.get(key) for key in ("reference_subject", "probe_subject", "reference_session", "probe_session")]
        if not all(isinstance(value, str) and value.strip() for value in labels):
            raise ValueError("Each case needs opaque subject and session labels")
        reference_subject, probe_subject, reference_session, probe_session = labels
        if item["label"] == "genuine" and reference_subject != probe_subject:
            raise ValueError("Genuine cases must have the same subject label")
        if item["label"] == "impostor" and reference_subject == probe_subject:
            raise ValueError("Impostor cases must have different subject labels")
        if reference_session == probe_session:
            raise ValueError("Reference and probe must come from separate sessions")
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
        resolved_refs, resolved_frames = resolve(refs), resolve(frames)
        ref_hashes = tuple(digest(path) for path in resolved_refs)
        frame_hashes = tuple(digest(path) for path in resolved_frames)
        if len(set(ref_hashes)) != len(ref_hashes):
            raise ValueError("Reference images must have distinct contents")
        if item["label"] != "spoof" and (len(set(frame_hashes)) != len(frame_hashes)
                                          or set(ref_hashes).intersection(frame_hashes)):
            raise ValueError("Live probes must contain distinct frames separate from references")
        sources = [(ref_hashes, reference_subject, reference_session)]
        if item["label"] != "spoof":
            sources.append((frame_hashes, probe_subject, probe_session))
        for hashes, subject, session in sources:
            for image_hash in hashes:
                if provenance.setdefault(image_hash, (subject, session)) != (subject, session):
                    raise ValueError("An image has conflicting subject or session labels")
        # Repeated frames are valid for explicitly labeled static replay attacks.
        case_key = (item["label"], tuple(sorted(ref_hashes)), frame_hashes)
        if case_key in seen_cases:
            raise ValueError("Duplicate evaluation case")
        seen_cases.add(case_key)
        cases.append((item["label"], resolved_refs, resolved_frames))
    if {case[0] for case in cases} != set(LABELS):
        raise ValueError("Include genuine, impostor and spoof cases")
    return cases


LIVENESS_REJECTIONS = ("LIVENESS_FAILED", "LIVENESS_UNCERTAIN", "LIVENESS_MOTION_INSUFFICIENT")


def expected_result(label, result):
    if label == "genuine":
        return result.get("match") is True and result.get("liveness_passed") is True
    if label == "impostor":
        return (result.get("match") is False and result.get("liveness_passed") is True
                and result.get("code") in ("BIOMETRIC_MISMATCH", "IDENTITY_UNCERTAIN"))
    # A missing face, bad image or unavailable model is inconclusive for spoofing.
    return result.get("match") is False and result.get("code") in LIVENESS_REJECTIONS


def decision_rates(observations):
    """Report denominator and exclusions. Quality or runtime errors are inconclusive."""
    genuine, impostor, live, spoof = [], [], [], []
    for label, result in observations:
        passed = result.get("liveness_passed") is True
        rejected = result.get("code") in LIVENESS_REJECTIONS
        if passed or rejected:
            (spoof if label == "spoof" else live).append(passed)
        if passed and label != "spoof" and result.get("code") in ("MATCH", "BIOMETRIC_MISMATCH", "IDENTITY_UNCERTAIN"):
            (genuine if label == "genuine" else impostor).append(result.get("match") is True)

    def rate(count, total):
        return {"count": count, "total": total, "rate": count / total if total else None}

    return {
        "genuine_match": rate(sum(genuine), len(genuine)),
        "false_rejection": rate(genuine.count(False), len(genuine)),
        "false_acceptance": rate(sum(impostor), len(impostor)),
        "liveness_accuracy": rate(sum(live) + spoof.count(False), len(live) + len(spoof)),
        "liveness_inconclusive": len(observations) - len(live) - len(spoof),
        "spoof_accepted_as_live": rate(sum(spoof), len(spoof)),
        "genuine_end_to_end": rate(sum(genuine), sum(label == "genuine" for label, _ in observations)),
    }


def evaluate(cases, models, threshold, pad_threshold):
    report = {label: {"cases": 0, "expected_baseline": 0, "expected_two_threads": 0,
                      "decision_differences": 0, "unsafe_accepts": 0} for label in LABELS}
    timings = {1: [], 2: []}
    observations = {1: [], 2: []}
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
                observations[threads].append((label, results[-1]))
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
            "rates_by_threads": {str(n): decision_rates(rows) for n, rows in observations.items()},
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
