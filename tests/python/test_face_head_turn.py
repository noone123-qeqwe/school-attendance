import base64
import sys
import unittest
from pathlib import Path
from unittest import mock

import numpy as np

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
import face_head_turn as turn
import match_profile_face as m

# Right eye, left eye, nose tip, right and left mouth corner. x is the person's own left, z is toward the camera.
HEAD = np.array([[-32, -35, 0], [32, -35, 0], [0, 0, 32], [-25, 35, 2], [25, 35, 2]], dtype=float)


def seen(yaw, flat=False, distance=600.0, focal=1100.0):
    """The five points of a head, or of a flat photo of that head, turned by `yaw` degrees."""
    angle = np.radians(yaw)
    points = HEAD * [1, 1, 0] if flat else HEAD
    x = points[:, 0] * np.cos(angle) + points[:, 2] * np.sin(angle)
    z = points[:, 2] * np.cos(angle) - points[:, 0] * np.sin(angle)
    depth = distance - z
    return np.c_[320 + focal * x / depth, 240 + focal * points[:, 1] / depth]


def face(points):
    return np.r_[[200, 150, 240, 300], points.ravel(), [.95]].astype(np.float32)


class HeadTurnTests(unittest.TestCase):
    def setUp(self):
        self.runtime = mock.Mock()
        self.detector = mock.Mock()
        self.runtime.detector.return_value = (self.detector, [None])
        self.rec = self.runtime.recognizer.return_value
        self.rec.feature.return_value = np.ones((1, 128), dtype="float32")
        self.rec.match.return_value = .6
        self.rec.alignCrop.return_value = np.full((112, 112, 3), 120, np.uint8)
        self.req = {
            "mode": "head_turns", "turns": ["left", "right", "left"], "threshold": .363,
            "detector_model": "d", "recognizer_model": "r",
            "reference_embeddings": [m.encode_embedding(np.ones((1, 128), dtype="float32"))],
            "frames_b64": [base64.b64encode(bytes([i])).decode() for i in range(4)],
        }

    def execute(self, poses, **changes):
        found = iter([(np.zeros((8, 8, 3), np.uint8), face(points)) for points in poses])
        with mock.patch.object(turn, "_find_face", side_effect=lambda *_: next(found)):
            return m.handle_request(dict(self.req, **changes), self.runtime)[0]

    def test_a_turned_head_shows_depth_and_a_tilted_photo_does_not(self):
        front = seen(0)
        self.assertGreater(turn.nose_shift(front, seen(40)), turn.MIN_SHIFT)
        self.assertLess(turn.nose_shift(front, seen(-40)), -turn.MIN_SHIFT)
        for yaw in range(-60, 61, 5):
            self.assertLess(abs(turn.nose_shift(seen(0, flat=True), seen(yaw, flat=True))), .15)

    def test_requested_turns_pass_and_the_detector_limit_is_restored(self):
        result = self.execute([seen(0), seen(40), seen(-40), seen(42)])
        self.assertTrue(result["ok"])
        self.assertEqual(result["code"], "HEAD_TURNS_PASSED")
        self.assertEqual(self.detector.setScoreThreshold.call_args_list[-1], mock.call(.9))

    def test_wrong_side_no_turn_and_flat_photo_are_refused(self):
        for poses in ([seen(0), seen(-40), seen(40), seen(-40)], [seen(0)] * 4,
                      [seen(y, flat=True) for y in (0, 40, -40, 40)], [seen(0), seen(40), seen(-40), seen(-40)]):
            result = self.execute(poses)
            self.assertFalse(result["ok"])
            self.assertEqual(result["code"], "HEAD_TURN_FAILED")
        self.rec.feature.assert_not_called()

    def test_first_picture_must_look_straight_ahead(self):
        self.assertEqual(self.execute([seen(25), seen(60), seen(-40), seen(60)])["code"], "LIVE_POSE_MISMATCH")

    def test_another_persons_head_is_refused(self):
        poses = [seen(0), seen(40), seen(-40), seen(40)]
        self.rec.match.return_value = .36
        self.assertEqual(self.execute(poses)["code"], "BIOMETRIC_MISMATCH")
        self.rec.match.side_effect = [.6] + [.19] * 20
        self.assertEqual(self.execute(poses)["code"], "LIVE_FRAME_INCONSISTENT")

    def test_malformed_and_repeated_pictures_are_refused(self):
        poses = [seen(0), seen(40), seen(-40), seen(40)]
        frames = self.req["frames_b64"]
        self.assertEqual(self.execute(poses, frames_b64=[frames[0]] * 4)["code"], "LIVENESS_FAILED")
        for change in ({"turns": ["left"]}, {"turns": ["up"] * 3}, {"frames_b64": frames[:3]}, {"threshold": 0}):
            self.assertFalse(self.execute(poses, **change)["ok"])


if __name__ == "__main__":
    unittest.main()
