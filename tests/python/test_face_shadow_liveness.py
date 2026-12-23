import base64
import sys
import unittest
from pathlib import Path
from unittest import mock

import cv2
import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
import face_context_liveness as context
import match_profile_face as m


class Net:
    def __init__(self, logits):
        self.logits = logits

    def setInput(self, blob):
        self.blob = blob

    def forward(self):
        return np.array([self.logits], dtype=np.float32)


class ShadowLivenessTests(unittest.TestCase):
    def setUp(self):
        self.runtime = mock.Mock()
        self.runtime.detector.return_value = (object(), [None])
        self.runtime.context_net.return_value = Net([0.0, 4.0, 0.0])
        frame = cv2.imencode(".png", np.full((640, 480, 3), 120, np.uint8))[1].tobytes()
        self.req = {
            "mode": "shadow_liveness", "detector_model": "d", "pad_model": "p",
            "shadow_models": {"v2": "a", "v1se": "b"},
            "frames_by_index": {"0": base64.b64encode(frame).decode()},
        }
        self.face = np.array([120, 200, 240, 300] + [0] * 10 + [.95], dtype=np.float32)

    def test_returns_numbers_only_and_no_decision(self):
        with mock.patch.object(m, "detect_primary_face", return_value=(self.face, 480, 640)), \
                mock.patch.object(m, "_score_pad_crop", return_value=.42):
            out, status = m.handle_request(self.req, self.runtime)
        self.assertEqual(status, 0)
        self.assertEqual(set(out), {"ok", "scores"})
        frame = out["scores"]["0"]
        self.assertTrue(all(isinstance(v, (int, float)) for v in frame.values()))
        self.assertEqual(frame["mn3"], .42)
        self.assertGreater(frame["v2"], .9)

    def test_an_unusable_frame_does_not_hide_the_others(self):
        self.req["frames_by_index"]["1"] = "not base64!"
        with mock.patch.object(m, "detect_primary_face", return_value=(self.face, 480, 640)), \
                mock.patch.object(m, "_score_pad_crop", return_value=.42):
            out, _ = m.handle_request(self.req, self.runtime)
        self.assertIn("v2", out["scores"]["0"])
        self.assertEqual(out["scores"]["1"], {"error": "LIVE_IMAGE_UNREADABLE"})

    def test_context_crop_keeps_its_size_at_the_picture_edge(self):
        image = np.zeros((1000, 1000, 3), np.uint8)
        middle = context.context_crop(image, (450, 450, 100, 100), 2.7).shape
        self.assertEqual(context.context_crop(image, (0, 0, 100, 100), 2.7).shape, middle)
        self.assertEqual(context.context_crop(image, (900, 900, 100, 100), 2.7).shape, middle)


class ContextPadTests(unittest.TestCase):
    """The two-model check that replaces MN3 for listed accounts."""

    def frame(self, v2, v1se, threshold=.9, enforce=True):
        pad = context.ContextPad({"v2": Net(v2), "v1se": Net(v1se)})
        image = np.full((640, 480, 3), 120, np.uint8)

        def inspected(*args, make_pad_crops=None, **kwargs):
            crops = make_pad_crops(image, 120, 200, 240, 300, 480, 640)
            return (0, .5), (.5, .5, .5, .5), crops, np.zeros((112, 112, 3), np.uint8), None, 240

        with mock.patch.object(m, "inspect_attendance_frame", side_effect=inspected), \
                mock.patch.object(m, "_validate_aligned_crop", return_value=(np.zeros((112, 112), np.uint8), 50)), \
                mock.patch.object(m, "_has_specular_eye_glare", return_value=(False, False)), \
                mock.patch.object(m, "_score_pad_crop", side_effect=AssertionError("MN3 must not be used")):
            return m._frontal_sample(b"x", None, None, [None], pad, threshold, enforce)

    REAL, UNSURE, FAKE = [0., 9., 0.], [0., 2., 0.], [9., 0., 0.]

    def test_both_models_must_see_a_real_face(self):
        self.assertGreater(self.frame(self.REAL, self.REAL)[2], .9)
        for pair in ((self.FAKE, self.REAL), (self.REAL, self.FAKE)):
            for enforce in (True, False):
                with self.assertRaisesRegex(ValueError, "LIVENESS_FAILED"):
                    self.frame(*pair, enforce=enforce)
        with self.assertRaisesRegex(ValueError, "LIVENESS_UNCERTAIN"):
            self.frame(self.REAL, self.UNSURE)

    def pads(self, **extra):
        runtime = mock.Mock()
        runtime.detector.return_value = (object(), [None])
        seen = []

        def sample(source, detector, recognizer, state, pad, *args, **kwargs):
            seen.append(pad)
            raise ValueError("LIVENESS_FAILED")

        req = {"mode": "extract_samples", "poses": ["front"] * 5, "threshold": .363, "pad_threshold": .9,
               "pad_model": "mn3", "detector_model": "d", "recognizer_model": "r",
               "frames_by_index": {"0": base64.b64encode(b"x").decode()}, **extra}
        with mock.patch.object(m, "_frontal_sample", side_effect=sample):
            return m.handle_request(req, runtime)[0], runtime, seen

    def test_mn3_still_checks_everyone_else(self):
        _, runtime, seen = self.pads()
        self.assertIs(seen[0], runtime.pad.return_value)
        runtime.context_net.assert_not_called()

    def test_listed_accounts_use_the_pair_and_broken_settings_fail_closed(self):
        _, runtime, seen = self.pads(pad_context_models={"v2": "a", "v1se": "b"})
        self.assertIsInstance(seen[0], context.ContextPad)
        runtime.pad.assert_not_called()
        for broken in ({}, {"v2": "a"}, {"v2": "a", "v1se": ""}, "a"):
            out, _, seen = self.pads(pad_context_models=broken)
            self.assertEqual((out["ok"], out["code"], seen), (False, "MATCHER_UNAVAILABLE", []))


if __name__ == "__main__":
    unittest.main()
