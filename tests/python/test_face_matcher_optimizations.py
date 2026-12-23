import base64
import json
import os
import struct
import sys
import tempfile
import unittest
from unittest import mock

import scripts.match_profile_face as matcher


class DummyPixels:
    def __init__(self, value):
        self.value = float(value)

    def __sub__(self, other):
        return DummyPixels(abs(self.value - other.value))

    def __abs__(self):
        return self

    def mean(self):
        return self.value


class FaceMatcherOptimizationTests(unittest.TestCase):
    def test_detector_input_size_is_not_reapplied_when_unchanged(self):
        det = mock.MagicMock()
        state = [None]
        matcher._set_detector_input_size(det, (640, 480), state)
        matcher._set_detector_input_size(det, (640, 480), state)
        matcher._set_detector_input_size(det, (640, 480), state)
        matcher._set_detector_input_size(det, (480, 480), state)
        self.assertEqual(det.setInputSize.call_count, 2)
        det.setInputSize.assert_any_call((640, 480))
        det.setInputSize.assert_any_call((480, 480))

    def test_embedding_encode_decode_is_bit_exact_and_rejects_corrupt_inputs(self):
        if matcher.np is None:
            self.skipTest("NumPy not installed")
        np = matcher.np
        rng = np.random.default_rng(123)
        vec = rng.standard_normal((1, 128)).astype(np.float32)
        encoded = matcher.encode_embedding(vec)
        decoded = matcher.decode_embedding(encoded)
        self.assertEqual(decoded.shape, (1, 128))
        self.assertEqual(decoded.dtype, np.float32)
        self.assertTrue(np.array_equal(vec, decoded))

        # Wrong length
        with self.assertRaises(RuntimeError):
            matcher.decode_embedding(base64.b64encode(b"\x00" * 16).decode("ascii"))
        # Zero vector
        with self.assertRaises(RuntimeError):
            matcher.decode_embedding(base64.b64encode(b"\x00" * 512).decode("ascii"))
        # NaN value
        nan_bytes = struct.pack("<f", float("nan")) + b"\x00" * 508
        with self.assertRaises(RuntimeError):
            matcher.decode_embedding(base64.b64encode(nan_bytes).decode("ascii"))

    def test_attendance_pipeline_fails_fast_on_motion_before_loading_pad_or_extracting_sface(self):
        runtime = mock.MagicMock()
        det = mock.MagicMock()
        rec = mock.MagicMock()
        runtime.detector.return_value = (det, [None])
        runtime.recognizer.return_value = rec

        # First frame has invalid front yaw (0.45 > 0.14) -> must stop on frame 0
        with mock.patch.object(
            matcher,
            "inspect_attendance_frame",
            return_value=((0.45, 0.5), (0.5, 0.5, 0.4, 0.5), "pad0", "aligned0", DummyPixels(10.0)),
        ) as inspect_mock:
            out = matcher._run_attendance_pipeline(
                [b"f"] * 14,
                ["front", "left", "right", "up", "down"],
                None,
                [b"r"] * 3,
                runtime,
                "y.onnx",
                "s.onnx",
                "p.onnx",
                0.363,
                0.90,
                True,
            )

        self.assertFalse(out["match"])
        self.assertEqual(out["code"], "LIVE_POSE_MISMATCH")
        self.assertEqual(inspect_mock.call_count, 1, "should stop immediately on first failing motion frame")
        runtime.pad.assert_not_called()
        rec.feature.assert_not_called()

    def test_pad_fail_fast_stops_immediately_below_half_and_preserves_uncertain_vs_failed(self):
        pad = mock.MagicMock()
        with mock.patch.object(matcher, "_score_pad_crop", side_effect=[0.98, 0.12, 0.99, 0.99]) as score_mock:
            ok, code = matcher._check_pad_fail_fast(["c0", "c1", "c2", "c3"], pad, 0.90)
        self.assertFalse(ok)
        self.assertEqual(code, "LIVENESS_FAILED")
        self.assertEqual(score_mock.call_count, 2)

        # Uncertain (0.75) followed by hard spoof (0.20) must still yield LIVENESS_FAILED
        with mock.patch.object(matcher, "_score_pad_crop", side_effect=[0.98, 0.75, 0.20, 0.99]) as score_mock:
            ok, code = matcher._check_pad_fail_fast(["c0", "c1", "c2", "c3"], pad, 0.90)
        self.assertFalse(ok)
        self.assertEqual(code, "LIVENESS_FAILED")
        self.assertEqual(score_mock.call_count, 3)

        # Uncertain (0.75) with all remaining >= 0.50 yields LIVENESS_UNCERTAIN
        with mock.patch.object(matcher, "_score_pad_crop", side_effect=[0.98, 0.75, 0.95, 0.99]) as score_mock:
            ok, code = matcher._check_pad_fail_fast(["c0", "c1", "c2", "c3"], pad, 0.90)
        self.assertFalse(ok)
        self.assertEqual(code, "LIVENESS_UNCERTAIN")
        self.assertEqual(score_mock.call_count, 4)

    def test_runtime_reuses_models_until_idle_unload_and_reloads_when_file_changes(self):
        with tempfile.NamedTemporaryFile(delete=False) as tf:
            tf.write(b"v1")
            model_path = tf.name
        try:
            rt = matcher.MatcherRuntime()
            with mock.patch.object(matcher.cv2, "FaceDetectorYN") as det_cls, \
                 mock.patch.object(matcher.time, "monotonic", return_value=1000) as clock:
                det_cls.create.side_effect = [mock.MagicMock(name="d1"), mock.MagicMock(name="d2")]
                d1, _ = rt.detector(model_path)
                d1_again, _ = rt.detector(model_path)
                self.assertIs(d1, d1_again)
                self.assertEqual(det_cls.create.call_count, 1)

                clock.return_value = 1400
                rt.maybe_unload(300)
                d2, _ = rt.detector(model_path)
                self.assertIsNot(d1, d2)
                self.assertEqual(det_cls.create.call_count, 2)
        finally:
            os.unlink(model_path)

    def test_handle_request_rejects_malformed_requests_closed(self):
        rt = matcher.MatcherRuntime()
        for bad in (None, {}, {"mode": "unknown"}, {"mode": "attendance", "threshold": 2.0}):
            payload, code = matcher.handle_request(bad, rt)
            self.assertFalse(payload["match"])
            self.assertEqual(payload["code"], "MATCHER_UNAVAILABLE")
            self.assertEqual(code, 2)

    @mock.patch.object(matcher, "distinct_score", return_value=1.0)
    def test_best_reference_score_clamps_tiny_float32_overshoot_and_rejects_invalid(self, _distinct):
        rec = mock.MagicMock()
        rec.match.return_value = 1.0000001
        self.assertEqual(matcher.best_reference_score(["r"], "f", rec), 1.0)
        rec.match.return_value = -1.0000001
        self.assertEqual(matcher.best_reference_score(["r"], "f", rec), -1.0)
        rec.match.return_value = 1.01
        with self.assertRaises(RuntimeError):
            matcher.best_reference_score(["r"], "f", rec)

    def test_two_stage_detection_accepts_high_confidence_fast_pass_and_falls_back_when_low(self):
        if matcher.np is None:
            self.skipTest("NumPy not installed")
        np = matcher.np
        img = np.zeros((640, 640, 3), dtype=np.uint8)
        high_face = [np.array([10, 10, 100, 100] + [0] * 10 + [0.95], dtype=np.float32)]
        low_face = [np.array([10, 10, 100, 100] + [0] * 10 + [0.905], dtype=np.float32)]
        two_faces = high_face + high_face

        det = mock.MagicMock()
        state = [None]
        with mock.patch.object(matcher, "_detect_at_scale", side_effect=[high_face]) as dm:
            face, _, _ = matcher.detect_primary_face(img, det, "LIVE", size_state=state, fast_max_side=320)
            self.assertEqual(dm.call_count, 1, "high-confidence fast pass must skip 640px pass")
            self.assertAlmostEqual(float(face[0]), 20.0, places=3)

        with mock.patch.object(matcher, "_detect_at_scale", side_effect=[low_face, high_face]) as dm:
            face, _, _ = matcher.detect_primary_face(img, det, "LIVE", size_state=state, fast_max_side=320)
            self.assertEqual(dm.call_count, 2, "low-confidence fast pass must fall back to full 640px")
            self.assertAlmostEqual(float(face[0]), 10.0, places=3)

        with mock.patch.object(matcher, "_detect_at_scale", side_effect=[two_faces]) as dm:
            with self.assertRaisesRegex(ValueError, "LIVE_MULTIPLE_FACES"):
                matcher.detect_primary_face(img, det, "LIVE", size_state=state, fast_max_side=320)
            self.assertEqual(dm.call_count, 1)

    def test_precise_liveness_detection_uses_full_resolution_even_when_fast_score_is_high(self):
        if matcher.np is None:
            self.skipTest("NumPy not installed")
        np = matcher.np
        img = np.zeros((640, 640, 3), dtype=np.uint8)
        full_face = [np.array([10, 10, 100, 100] + [0] * 10 + [0.95], dtype=np.float32)]
        det = mock.MagicMock()
        state = [None]

        with mock.patch.object(matcher, "_detect_at_scale", return_value=full_face) as detect:
            face, _, _ = matcher.detect_primary_face(
                img,
                det,
                "LIVE",
                size_state=state,
                fast_max_side=320,
                require_precise_landmarks=True,
            )

        self.assertEqual(detect.call_count, 1, "liveness must use one full-resolution landmark detection")
        detect.assert_called_once_with(img, det, 1.0, 640, 640, state)
        self.assertAlmostEqual(float(face[0]), 10.0, places=3)

    def test_attendance_frame_inspection_requires_precise_landmarks(self):
        with mock.patch.object(matcher, "_decode_image", return_value=object()), mock.patch.object(
            matcher, "detect_primary_face", side_effect=ValueError("LIVE_FACE_NOT_FOUND")
        ) as detect:
            with self.assertRaisesRegex(ValueError, "LIVE_FACE_NOT_FOUND"):
                matcher.inspect_attendance_frame(b"frame", mock.MagicMock(), mock.MagicMock(), fast_max_side=320)

        self.assertIs(detect.call_args.kwargs.get("require_precise_landmarks"), True)

    def test_attendance_motion_accepts_natural_ordered_turns_and_rejects_missing_turn(self):
        poses = ["front", "left", "right", "up", "down"]
        measured = [
            (0.00, 0.50), (0.01, 0.50),
            (0.00, 0.50), (0.19, 0.50), (0.20, 0.51),
            (0.01, 0.50), (-0.19, 0.50), (-0.20, 0.49),
            (0.00, 0.50), (0.00, 0.35), (0.01, 0.36),
            (0.00, 0.50), (0.00, 0.65), (-0.01, 0.64),
        ]
        box = (0.5, 0.5, 0.4, 0.5)
        samples = [
            (pose, box, 0.98, "feature", DummyPixels(index * 10))
            for index, pose in enumerate(measured)
        ]

        self.assertTrue(matcher.attendance_motion(samples, poses))

        missing_left_turn = list(samples)
        missing_left_turn[3] = ((0.08, 0.50), box, 0.98, "feature", DummyPixels(30))
        self.assertFalse(matcher.attendance_motion(missing_left_turn, poses))

    def test_thumb_roundtrip_and_precomputed_attendance_skips_streamed_frames(self):
        if matcher.np is None:
            self.skipTest("NumPy not installed")
        np = matcher.np
        thumb = np.arange(32 * 32, dtype=np.uint8).reshape(32, 32).astype(np.float32)
        self.assertTrue(np.array_equal(thumb, matcher.decode_thumb(matcher.encode_thumb(thumb))))

        vec = np.ones((1, 128), dtype=np.float32)
        emb = matcher.encode_embedding(vec)
        precomputed = {
            str(i): {
                "pose": [0.0, 0.5],
                "box": [0.5, 0.5, 0.4, 0.5],
                "pad_score": 0.98,
                "embedding_b64": emb,
                "thumb_b64": matcher.encode_thumb(np.full((32, 32), i * 10, dtype=np.float32)),
            }
            for i in range(11)
        }
        raw_remaining = {11: b"f11", 12: b"f12", 13: b"f13"}

        rt = mock.MagicMock()
        det = mock.MagicMock()
        rec = mock.MagicMock()
        pad = mock.MagicMock()
        rt.detector.return_value = (det, [None])
        rt.recognizer.return_value = rec
        rt.pad.return_value = pad
        rec.feature.return_value = vec
        rec.match.return_value = 0.85

        with mock.patch.object(
            matcher,
            "inspect_attendance_frame",
            return_value=((0.0, 0.5), (0.5, 0.5, 0.4, 0.5), np.zeros((128, 128, 3), np.uint8), np.zeros((112, 112, 3), np.uint8), np.full((32, 32), 200, dtype=np.float32)),
        ) as insp, mock.patch.object(matcher, "_score_pad_crop", return_value=0.97) as pad_m, \
             mock.patch.object(matcher, "check_attendance_motion_step", return_value=True):
            out = matcher._run_attendance_pipeline(
                raw_remaining,
                ["front", "left", "right", "up", "down"],
                [emb],
                None,
                rt,
                "y.onnx",
                "s.onnx",
                "p.onnx",
                0.363,
                0.90,
                False,
                precomputed_samples=precomputed,
            )

        self.assertTrue(out["match"])
        self.assertEqual(out["code"], "MATCH")
        self.assertEqual(insp.call_count, 3, "only remaining 3 unstreamed frames should be detected")
        self.assertEqual(pad_m.call_count, 3, "only remaining 3 unstreamed frames should run PAD")
        self.assertEqual(rec.feature.call_count, 3, "only remaining 3 unstreamed frames should run SFace")


if __name__ == "__main__":
    unittest.main()
