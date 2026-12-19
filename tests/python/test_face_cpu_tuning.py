import unittest
from unittest.mock import patch
from unittest.mock import Mock

from scripts.face_cpu_tuning import cpu_capacity, select_cpu_threads
from scripts import match_profile_face as matcher


class CpuTuningTests(unittest.TestCase):
    def fixture(self, costs=None, mismatch=False, failure=False, capacity=2):
        state = {"threads": 1, "time": 0.0, "runs": 0}
        costs = costs or {1: .1, 2: .06}

        def set_threads(value):
            state["threads"] = value

        def run():
            state["runs"] += 1
            if failure:
                raise RuntimeError("unavailable")
            state["time"] += costs[state["threads"]]
            return state["threads"] if mismatch else 1

        result = select_cpu_threads(set_threads, run, lambda a, b: a == b, capacity, lambda: state["time"])
        return result, state

    def test_selects_only_measurably_faster_equivalent_output(self):
        report, state = self.fixture()
        self.assertEqual(report["threads"], 2)
        self.assertEqual(state["threads"], 2)
        for kwargs, reason in (({"mismatch": True}, "output_mismatch"),
                               ({"failure": True}, "calibration_failed"),
                               ({"costs": {1: .1, 2: .095}}, "insufficient_improvement"),
                               ({"capacity": 1}, "capacity")):
            report, state = self.fixture(**kwargs)
            self.assertEqual(report["reason"], reason)
            self.assertEqual(state["threads"], 1)

    def test_capacity_respects_quota_and_affinity(self):
        with patch("scripts.face_cpu_tuning.os.sched_getaffinity", return_value={0, 1, 2, 3}, create=True):
            self.assertEqual(cpu_capacity(.5), 1)
            self.assertEqual(cpu_capacity(1.9), 1)
            self.assertEqual(cpu_capacity(2), 2)
            self.assertEqual(cpu_capacity(8), 2)

    @unittest.skipUnless(matcher.np is not None, "Requires NumPy")
    def test_failed_runtime_calibration_restores_detector_and_is_not_repeated(self):
        runtime = matcher.MatcherRuntime()
        detector = Mock()
        detector.detect.side_effect = RuntimeError("unavailable")
        size = [(320, 320)]
        with patch.object(matcher, "_file_signature", side_effect=lambda path: (path,)), \
             patch.object(runtime, "detector", return_value=(detector, size)), \
             patch.object(runtime, "recognizer", return_value=Mock()), \
             patch.object(runtime, "pad", return_value=Mock()), \
             patch.object(matcher, "_cgroup_cpu_quota", return_value=2), \
             patch.object(matcher, "cpu_capacity", return_value=2), \
             patch.object(matcher.cv2, "setNumThreads") as threads:
            report = runtime.tune_cpu("detector", "recognizer", "pad")
            self.assertEqual(report["reason"], "calibration_failed")
            self.assertEqual(size, [(320, 320)])
            detector.setInputSize.assert_any_call((640, 640))
            detector.setInputSize.assert_called_with((320, 320))
            threads.assert_called_with(1)
            self.assertIsNone(runtime.tune_cpu("detector", "recognizer", "pad"))


if __name__ == "__main__":
    unittest.main()
