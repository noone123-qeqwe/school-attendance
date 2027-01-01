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
        }

    def execute(self, front, *groups, **changes):
        """Every picture is a head pose, or None when no face is found."""
        poses = [front, *(pose for group in groups for pose in group)]
        names = [base64.b64encode(bytes([i])).decode() for i in range(len(poses))]
        rest = iter(names[1:])
        request = dict(self.req, front_b64=names[0], turns_b64=[[next(rest) for _ in group] for group in groups])

        def find(source, *_):
            if poses[source[0]] is None:
                raise ValueError("LIVE_FACE_NOT_FOUND")
            return np.zeros((8, 8, 3), np.uint8), face(poses[source[0]])

        with mock.patch.object(turn, "_find_face", side_effect=find):
            return m.handle_request(dict(request, **changes), self.runtime)[0]

    def test_a_turned_head_shows_depth_and_a_tilted_photo_does_not(self):
        front = seen(0)
        self.assertGreater(turn.nose_shift(front, seen(40)), turn.MIN_SHIFT)
        self.assertLess(turn.nose_shift(front, seen(-40)), -turn.MIN_SHIFT)
        for yaw in range(-60, 61, 5):
            self.assertLess(abs(turn.nose_shift(seen(0, flat=True), seen(yaw, flat=True))), .15)

    def test_one_good_picture_of_each_turn_is_enough(self):
        result = self.execute(seen(0), [None, seen(15), seen(40), seen(41)][:3], [seen(-42)], [seen(38), seen(39)])
        self.assertTrue(result["ok"])
        self.assertEqual(result["code"], "HEAD_TURNS_PASSED")
        self.assertEqual([len(group) for group in result["shifts"]], [3, 1, 1], "no need to look at more pictures after a good one")
        self.assertIsNone(result["shifts"][0][0])
        self.assertEqual(self.detector.setScoreThreshold.call_args_list[-1], mock.call(.9))

    def test_wrong_side_no_turn_flat_photo_and_a_single_side_are_refused(self):
        for groups in ([[seen(-40)] * 3, [seen(40)] * 3, [seen(-40)] * 3], [[seen(0)] * 3, [seen(5)] * 3, [seen(1)] * 3],
                       [[seen(40)] * 3, [None] * 3, [seen(40)] * 3], [[seen(40)] * 3, [seen(-40)] * 3, [seen(-40)] * 3],
                       [[seen(40, flat=True)] * 3, [seen(-40, flat=True)] * 3, [seen(40, flat=True)] * 3],
                       [[seen(40)], [seen(40), seen(42)], [seen(40)]]):
            result = self.execute(seen(0), *groups)
            self.assertFalse(result["ok"])
            self.assertEqual(result["code"], "HEAD_TURN_FAILED")

    def test_first_picture_must_look_straight_ahead(self):
        self.assertEqual(self.execute(seen(16), [seen(45)], [seen(-45)], [seen(45)])["code"], "HEAD_TURNS_PASSED")
        self.assertEqual(self.execute(seen(25), [seen(60)], [seen(-40)], [seen(60)])["code"], "LIVE_POSE_MISMATCH")

    def test_find_face_recovers_harsh_side_shadow_via_multiscale_fallback(self):
        import cv2
        canvas = np.zeros((720, 960, 3), dtype=np.uint8)
        canvas[:, :480] = 175
        canvas[:, 480:] = 18
        ok, enc = cv2.imencode(".jpg", canvas)
        self.assertTrue(ok)
        scaled_480 = 480.0 / 960.0
        raw_det = np.array([[150.0, 90.0, 140.0, 180.0,
                             190.0, 150.0, 250.0, 150.0, 220.0, 185.0,
                             196.0, 225.0, 244.0, 225.0, 0.82]], dtype=np.float32)

        calls = []

        def fake_detect(img, det, scale, w, h, state, denoise=False):
            calls.append((round(scale, 3), denoise, round(float(img.std()), 1)))
            if abs(scale - scaled_480) < 1e-3:
                return raw_det
            return None

        with mock.patch.object(m, "_detect_at_scale", side_effect=fake_detect):
            image, found = turn._find_face(enc.tobytes(), self.detector, [None], m)

        self.assertGreaterEqual(len(calls), 4)
        self.assertEqual(image.shape, (720, 960, 3))
        self.assertAlmostEqual(float(found[0]), 150.0 / scaled_480, places=2)
        self.assertAlmostEqual(float(found[4]), 190.0 / scaled_480, places=2)

    def test_the_turn_and_the_same_head_must_be_in_one_picture(self):
        self.rec.match.return_value = .36
        self.assertEqual(self.execute(seen(0), [seen(40)], [seen(-40)], [seen(40)])["code"], "BIOMETRIC_MISMATCH")
        self.rec.match.side_effect = [.6] + [.19] * 20
        self.assertEqual(self.execute(seen(0), [seen(5), seen(40)], [seen(-40)], [seen(40)])["code"], "HEAD_TURN_FAILED")

    def test_malformed_and_repeated_pictures_are_refused(self):
        groups = [seen(40)], [seen(-40)], [seen(41)]
        self.assertEqual(self.execute(seen(0), *groups, turns_b64=[["AA=="], ["Ag=="], ["Aw=="]])["code"], "LIVENESS_FAILED")
        for change in ({"turns": ["left"]}, {"turns": ["left"] * 3}, {"turns": ["left", "right"]}, {"turns_b64": [["AQ=="]]}, {"threshold": 0},
                       {"turns_b64": [[], ["AQ=="], ["Ag=="]]},
                       {"turns_b64": [["AQ==", "Ag==", "Aw==", "BA=="], ["BQ=="], ["Bg=="]]}):
            self.assertFalse(self.execute(seen(0), *groups, **change)["ok"])


if __name__ == "__main__":
    unittest.main()
