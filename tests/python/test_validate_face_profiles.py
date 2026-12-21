import json
from pathlib import Path
import tempfile
import unittest
from unittest import mock

import validate_face_profiles as validator


class FaceProfileValidationTests(unittest.TestCase):
    def test_rates_separate_quality_failures_liveness_and_identity_decisions(self):
        report = validator.decision_rates([
            ("genuine", {"code": "MATCH", "match": True, "liveness_passed": True}),
            ("genuine", {"code": "IDENTITY_UNCERTAIN", "match": False, "liveness_passed": True}),
            ("genuine", {"code": "LIVE_IMAGE_BLURRY"}),
            ("spoof", {"code": "LIVENESS_FAILED"}),
            ("impostor", {"code": "MATCHER_UNAVAILABLE"}),
        ])
        self.assertEqual(report["false_rejection"], {"count": 1, "total": 2, "rate": .5})
        self.assertEqual(report["genuine_end_to_end"]["rate"], 1 / 3)
        self.assertIsNone(report["false_acceptance"]["rate"])
        self.assertEqual(report["liveness_inconclusive"], 2)
        self.assertEqual(report["liveness_accuracy"]["total"], 3)

    def test_manifest_requires_all_labels_and_existing_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "reference.jpg").write_bytes(b"reference")
            frames = [f"frame-{i}.jpg" for i in range(5)]
            for i, frame in enumerate(frames):
                (root / frame).write_bytes(f"frame-{i}".encode())
                (root / f"other-{i}.jpg").write_bytes(f"other-{i}".encode())
            manifest = root / "manifest.json"
            cases = [{"label": label, "references": ["reference.jpg"],
                      "frames": [f"other-{i}.jpg" for i in range(5)] if label == "impostor" else frames,
                      "reference_subject": "subject-a", "probe_subject": "subject-b" if label == "impostor" else "subject-a",
                      "reference_session": "session-1", "probe_session": "session-2"}
                     for label in validator.LABELS]
            manifest.write_text(json.dumps(cases), encoding="utf-8")
            self.assertEqual(len(validator.load_cases(manifest)), 3)
            manifest.write_text(json.dumps(cases[:2]), encoding="utf-8")
            with self.assertRaises(ValueError):
                validator.load_cases(manifest)

    def test_rejects_leakage_duplicate_frames_and_inconsistent_labels(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for name in ("ref", "copy", *[f"f{i}" for i in range(5)]):
                (root / name).write_bytes(("ref" if name == "copy" else name).encode())
            for i in range(5):
                (root / f"other{i}").write_bytes(f"other{i}".encode())
            manifest = root / "manifest.json"
            cases = [{"label": label, "references": ["ref"],
                      "frames": [f"other{i}" if label == "impostor" else f"f{i}" for i in range(5)],
                      "reference_subject": "a", "probe_subject": "b" if label == "impostor" else "a",
                      "reference_session": "s1", "probe_session": "s2"} for label in validator.LABELS]
            import copy
            for index, key, value in ((0, "probe_subject", "b"), (1, "probe_subject", "a"),
                                      (0, "probe_session", "s1"), (0, "frames", ["copy", "f1", "f2", "f3", "f4"]),
                                      (0, "frames", ["f0"] * 5)):
                invalid = copy.deepcopy(cases)
                invalid[index][key] = value
                manifest.write_text(json.dumps(invalid), encoding="utf-8")
                with self.assertRaises(ValueError):
                    validator.load_cases(manifest)
            cases[2]["frames"] = ["copy"] * 5
            manifest.write_text(json.dumps(cases), encoding="utf-8")
            self.assertEqual(len(validator.load_cases(manifest)), 3)
            cases.append(cases[2].copy())
            manifest.write_text(json.dumps(cases), encoding="utf-8")
            with self.assertRaises(ValueError):
                validator.load_cases(manifest)
            cases.pop()
            cases[1]["frames"] = cases[0]["frames"]
            manifest.write_text(json.dumps(cases), encoding="utf-8")
            with self.assertRaises(ValueError):
                validator.load_cases(manifest)
            cases[0]["references"] = ["missing.jpg"]
            manifest.write_text(json.dumps(cases), encoding="utf-8")
            with self.assertRaises(ValueError):
                validator.load_cases(manifest)

    def test_rejections_must_exercise_the_expected_security_check(self):
        self.assertFalse(validator.expected_result("spoof", {"match": False, "code": "MATCHER_UNAVAILABLE"}))
        self.assertFalse(validator.expected_result("impostor", {"match": False, "code": "BIOMETRIC_MISMATCH"}))
        self.assertTrue(validator.expected_result("spoof", {"match": False, "code": "LIVENESS_FAILED"}))

    def test_comparison_fails_on_unsafe_accept_or_different_decision(self):
        cases = [(label, [], []) for label in validator.LABELS]
        responses = [
            ({"match": True, "liveness_passed": True, "code": "MATCH"}, 0),
            ({"match": True, "liveness_passed": True, "code": "MATCH"}, 0),
            ({"match": False, "liveness_passed": True, "code": "BIOMETRIC_MISMATCH"}, 0),
            ({"match": True, "liveness_passed": True, "code": "MATCH"}, 0),
            ({"match": False, "code": "LIVENESS_FAILED"}, 0),
            ({"match": False, "code": "LIVENESS_FAILED"}, 0),
        ]
        with mock.patch.object(validator.matcher, "handle_request", side_effect=responses):
            report = validator.evaluate(cases, {}, .363, .90)
        self.assertFalse(report["passed"])
        self.assertEqual(report["counts"]["impostor"]["decision_differences"], 1)
        self.assertEqual(report["counts"]["impostor"]["unsafe_accepts"], 1)


if __name__ == "__main__":
    unittest.main()
