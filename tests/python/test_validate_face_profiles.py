import json
from pathlib import Path
import tempfile
import unittest
from unittest import mock

import validate_face_profiles as validator


class FaceProfileValidationTests(unittest.TestCase):
    def test_manifest_requires_all_labels_and_existing_files(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "fixture.jpg").touch()
            manifest = root / "manifest.json"
            cases = [{"label": label, "references": ["fixture.jpg"], "frames": ["fixture.jpg"] * 5}
                     for label in validator.LABELS]
            manifest.write_text(json.dumps(cases), encoding="utf-8")
            self.assertEqual(len(validator.load_cases(manifest)), 3)
            manifest.write_text(json.dumps(cases[:2]), encoding="utf-8")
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
