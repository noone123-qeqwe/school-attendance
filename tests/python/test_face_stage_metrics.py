import unittest
from unittest import mock

from scripts import face_stage_metrics as metrics
from scripts import match_profile_face as matcher


class FaceStageMetricsTests(unittest.TestCase):
    def test_nested_stages_are_exclusive_and_context_is_reset(self):
        @metrics.timed_stage("detection")
        def detect():
            return "value"

        @metrics.timed_stage("quality")
        def quality():
            return detect()

        with mock.patch.object(metrics, "perf_counter_ns", side_effect=[0, 10, 30, 50]):
            with metrics.collect_stages() as times:
                self.assertEqual(quality(), "value")
        self.assertEqual(times, {"detection": 20, "quality": 30})
        self.assertEqual(metrics.milliseconds(times), {"detection": 0.0, "quality": 0.0})
        self.assertIsNone(metrics._active.get())

    def test_exception_is_timed_and_propagated(self):
        @metrics.timed_stage("liveness")
        def fail():
            raise ValueError("rejected")

        with metrics.collect_stages() as times:
            with self.assertRaisesRegex(ValueError, "rejected"):
                fail()
        self.assertIn("liveness", times)
        self.assertIsNone(metrics._active.get())

    def test_request_diagnostics_are_opt_in_and_leave_decision_unchanged(self):
        original = {"match": False, "code": "LIVENESS_FAILED"}
        with mock.patch.object(matcher, "_handle_request", side_effect=lambda *_: (dict(original), 0)):
            plain, _ = matcher.handle_request({"mode": "attendance"}, None)
            measured, _ = matcher.handle_request({"mode": "attendance", "_collect_stage_timings": True}, None)
        self.assertEqual(plain, original)
        self.assertEqual(measured.pop("_stage_timings_ms"), {})
        self.assertEqual(measured, original)


if __name__ == "__main__":
    unittest.main()
