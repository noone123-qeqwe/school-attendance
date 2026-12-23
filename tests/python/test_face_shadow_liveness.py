import base64
import sys
import unittest
from pathlib import Path
from unittest import mock

import cv2
import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
import face_shadow_liveness as shadow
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
        self.runtime.shadow.return_value = Net([0.0, 4.0, 0.0])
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
        middle = shadow.context_crop(image, (450, 450, 100, 100), 2.7).shape
        self.assertEqual(shadow.context_crop(image, (0, 0, 100, 100), 2.7).shape, middle)
        self.assertEqual(shadow.context_crop(image, (900, 900, 100, 100), 2.7).shape, middle)

    def test_no_check_reads_the_candidate_models(self):
        source = Path(m.__file__).read_text(encoding="utf-8")
        self.assertEqual(source.count("face_shadow_liveness"), 2)
        self.assertNotIn("runtime.shadow(", source)


if __name__ == "__main__":
    unittest.main()
