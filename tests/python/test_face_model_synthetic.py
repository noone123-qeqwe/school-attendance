"""Real-model checks on a generated drawing, never on application records."""
import base64
import os
from pathlib import Path
import unittest

from scripts import match_profile_face as matcher

MODEL_DIR = os.environ.get("FACE_TEST_MODEL_DIR")


@unittest.skipUnless(MODEL_DIR and matcher.np is not None, "Requires OpenCV and FACE_TEST_MODEL_DIR")
class SyntheticFaceModelTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        from synthetic_face_fixture import render_face
        cls.models = {key: str(Path(MODEL_DIR) / filename) for key, filename in (
            ("detector_model", "yunet.onnx"), ("recognizer_model", "sface.onnx"),
            ("pad_model", "anti-spoof-mn3.onnx"))}
        cls.image = render_face()
        cls.runtime = matcher.MatcherRuntime()
        cls.detector, cls.state = cls.runtime.detector(cls.models["detector_model"])
        cls.recognizer = cls.runtime.recognizer(cls.models["recognizer_model"])
        cls.pad = cls.runtime.pad(cls.models["pad_model"])

    @classmethod
    def tearDownClass(cls):
        cls.runtime.unload()

    def encoded(self, image):
        ok, data = matcher.cv2.imencode(".png", image)
        self.assertTrue(ok)
        return data.tobytes()

    def test_real_detection_and_embedding_agree_across_threads(self):
        cv, np = matcher.cv2, matcher.np
        previous = cv.getNumThreads()
        try:
            changed = cv.convertScaleAbs(self.image, alpha=.97, beta=5)
            outputs = []
            for threads in (1, 2):
                cv.setNumThreads(threads)
                reference, box = matcher.face_feature(self.encoded(self.image), self.detector,
                                                      self.recognizer, "PROFILE", size_state=self.state)
                probe, _ = matcher.face_feature(self.encoded(changed), self.detector,
                                                self.recognizer, "LIVE", size_state=self.state)
                self.assertEqual(reference.shape, (1, 128))
                self.assertTrue(all(0 < value < 1 for value in box))
                score = matcher.best_reference_score([reference], probe, self.recognizer)
                self.assertTrue(np.isfinite(score))
                outputs.append((reference.copy(), probe.copy(), score))
            np.testing.assert_allclose(outputs[0][0], outputs[1][0], rtol=1e-5, atol=1e-6)
            np.testing.assert_allclose(outputs[0][1], outputs[1][1], rtol=1e-5, atol=1e-6)
            self.assertAlmostEqual(outputs[0][2], outputs[1][2], places=5)
            self.assertEqual(outputs[0][2] >= .363, outputs[1][2] >= .363)
        finally:
            cv.setNumThreads(previous)

    def test_followed_off_centre_face_gets_the_same_anti_spoof_and_identity_crops(self):
        cv, np = matcher.cv2, matcher.np
        inspected = []
        for left in (320, 70):
            frame = np.full((720, 1280, 3), 110, dtype='uint8')
            frame[40:680, left:left + 640] = self.image
            inspected.append(matcher.inspect_attendance_frame(
                self.encoded(frame), self.detector, self.recognizer, size_state=self.state))
        (_, middle, middle_pad, middle_face, _), (_, side, side_pad, side_face, _) = inspected
        self.assertGreater(middle[0] - side[0], .15)
        scores = [matcher._score_pad_crop(crop, self.pad) for crop in (middle_pad, side_pad)]
        self.assertAlmostEqual(*scores, delta=.05)
        features = [matcher._face_embedding(self.recognizer, face).copy() for face in (middle_face, side_face)]
        self.assertGreater(matcher.best_reference_score([features[0]], features[1], self.recognizer), .95)

    def test_upright_jpeg_matches_the_same_preprocessing_in_both_orientations(self):
        cv, np = matcher.cv2, matcher.np
        for width, height, size in [(640, 480, 640), (1280, 720, 900), (720, 1280, 980)]:
            with self.subTest(width=width, height=height):
                frame = np.full((height, width, 3), 110, dtype='uint8')
                drawing = cv.resize(self.image, (size, size))
                rows, cols = min(height, size), min(width, size)
                y, x = (height - rows) // 2, (width - cols) // 2
                a, b = (size - rows) // 2, (size - cols) // 2
                frame[y:y+rows, x:x+cols] = drawing[a:a+rows, b:b+cols]
                ok, jpeg = cv.imencode('.jpg', frame, [cv.IMWRITE_JPEG_QUALITY, 92])
                self.assertTrue(ok)
                data = jpeg.tobytes()
                sample = matcher._frontal_frame(data, self.detector, self.recognizer, self.state)
                feature = matcher._checked_feature(self.recognizer, sample[3])
                reference, _ = matcher.face_feature(data, self.detector, self.recognizer, 'PROFILE',
                                                    size_state=self.state)
                cached = matcher.decode_embedding(matcher.encode_embedding(reference))
                np.testing.assert_allclose(feature, cached, rtol=1e-5, atol=1e-6)

    def test_dimmed_changed_hairline_preserves_facial_detail_but_drawing_fails_liveness(self):
        # Follow the browser's dim-login scenario through detection and alignment.
        # The synthetic drawing can exercise feature consistency, never prove identity.
        cv = matcher.cv2
        changed = self.image.copy()
        cv.ellipse(changed, (320, 166), (124, 60), 0, 0, 360, (23, 25, 32), -1)
        changed = cv.convertScaleAbs(changed, alpha=.62)
        changed[:, :180] = 250
        ok, jpeg = cv.imencode('.jpg', changed, [cv.IMWRITE_JPEG_QUALITY, 92])
        self.assertTrue(ok)
        frame = jpeg.tobytes()
        sample = matcher._frontal_frame(frame, self.detector, self.recognizer, self.state)
        probe = matcher._checked_feature(self.recognizer, sample[3])
        reference, _ = matcher.face_feature(self.encoded(self.image), self.detector, self.recognizer,
                                            'PROFILE', size_state=self.state)
        self.assertGreaterEqual(matcher.best_reference_score([reference], probe, self.recognizer), .363 + .025)

        request = dict(self.models, mode="extract_samples", poses=["front"] * 5,
                       threshold=.363, pad_threshold=.90,
                       frames_by_index={"0": base64.b64encode(frame).decode("ascii")})
        result, _ = matcher.handle_request(request, self.runtime)
        self.assertFalse(result.get("ok", False))
        self.assertIn(result.get("code"), ("LIVENESS_FAILED", "LIVENESS_UNCERTAIN"))

    def feature(self, image):
        sample = matcher._frontal_frame(self.encoded(image), self.detector, self.recognizer, self.state)
        return matcher._checked_feature(self.recognizer, sample[3])

    def test_changed_look_keeps_matching_the_enrolled_drawing_at_the_normal_cutoff(self):
        from synthetic_face_fixture import change_look
        plain = self.feature(self.image)
        with_glasses = self.feature(change_look(self.image, "glasses"))
        for look in ("beard", "fringe", "long hair", "glasses", "beard glasses", "fringe glasses"):
            with self.subTest(look=look):
                changed = self.feature(change_look(self.image, look))
                for enrolled in (plain, with_glasses):
                    self.assertGreaterEqual(
                        matcher.best_reference_score([enrolled], changed, self.recognizer), .363 + .025)

    def test_only_a_lens_reflection_is_reported_as_glare(self):
        # tests/browser/face-guidance-smoke.mjs draws the same two looks for the live camera.
        from synthetic_face_fixture import change_look
        sample = matcher._frontal_frame(self.encoded(change_look(self.image, "glasses")),
                                        self.detector, self.recognizer, self.state)
        self.assertEqual(matcher._has_specular_eye_glare(sample[4], sample[3]), (False, False))
        with self.assertRaisesRegex(ValueError, "LIVE_FACE_GLARE"):
            matcher._frontal_frame(self.encoded(change_look(self.image, "glasses glare")),
                                   self.detector, self.recognizer, self.state)

    def test_poor_cameras_and_light_keep_matching_the_enrolled_drawing(self):
        cv, np = matcher.cv2, matcher.np
        rng = np.random.default_rng(3)
        def light(scale):
            return np.clip(self.image * scale, 0, 255)
        def grain(image, amount):
            return np.clip(image + rng.normal(0, amount, image.shape), 0, 255).astype("uint8")
        shade = np.linspace(.35, 1.1, 640)[None, :, None]
        small = cv.resize(cv.resize(self.image, (320, 320), interpolation=cv.INTER_AREA), (640, 640))
        conditions = {"dark and grainy": grain(light(.4), 6), "bright": light(1.12).astype("uint8"),
                      "light from one side": light(shade).astype("uint8"), "grainy": grain(self.image, 12),
                      "low resolution": small, "slight motion blur": cv.blur(self.image, (5, 1))}
        enrolled = self.feature(self.image)
        for name, image in conditions.items():
            with self.subTest(condition=name):
                self.assertGreaterEqual(
                    matcher.best_reference_score([enrolled], self.feature(image), self.recognizer), .363 + .025)

    def test_real_liveness_model_rejects_the_drawing(self):
        image = base64.b64encode(self.encoded(self.image)).decode("ascii")
        request = dict(self.models, mode="extract_samples", poses=["front"] * 5,
                       threshold=.363, pad_threshold=.90, frames_by_index={"0": image})
        result, _ = matcher.handle_request(request, self.runtime)
        self.assertFalse(result.get("ok", False))
        self.assertIn(result.get("code"), ("LIVENESS_FAILED", "LIVENESS_UNCERTAIN"))

    def test_repeated_drawing_cannot_pass_full_verification(self):
        image = base64.b64encode(self.encoded(self.image)).decode("ascii")
        request = dict(self.models, mode="attendance", poses=["front"] * 5, threshold=.363,
                       pad_threshold=.90, frames_b64=[image] * 5, references_b64=[image])
        result, _ = matcher.handle_request(request, self.runtime)
        self.assertFalse(result.get("match", False))
        self.assertEqual(result.get("code"), "LIVENESS_FAILED")

    def test_dimmed_synthetic_drawing_still_fails_real_liveness_model(self):
        np = matcher.np
        for scale in (0.50, 0.38):
            with self.subTest(scale=scale):
                dimmed = np.clip(self.image.astype(np.float32) * scale, 0, 255).astype(np.uint8)
                encoded = base64.b64encode(self.encoded(dimmed)).decode("ascii")
                request = dict(self.models, mode="extract_samples", poses=["front"] * 5,
                               threshold=.363, pad_threshold=.90, frames_by_index={"0": encoded})
                result, _ = matcher.handle_request(request, self.runtime)
                self.assertFalse(result.get("ok", False))
                self.assertIn(result.get("code"), ("LIVENESS_FAILED", "LIVENESS_UNCERTAIN"))

    def test_newly_shaved_from_bearded_enrollment_matches_across_color_casts_and_phone_tilt(self):
        from synthetic_face_fixture import change_look
        cv, np = matcher.cv2, matcher.np
        bearded_enrolled = self.feature(change_look(self.image, "beard"))
        newly_shaved_glasses = change_look(self.image, "glasses")
        warm = np.clip(newly_shaved_glasses.astype(np.float32) * np.array([0.66, 1.02, 1.30]), 0, 255).astype(np.uint8)
        rot = cv.getRotationMatrix2D((320.0, 305.0), 18.0, 1.0)
        tilted_warm = cv.warpAffine(warm, rot, (640, 640), flags=cv.INTER_LINEAR,
                                    borderMode=cv.BORDER_CONSTANT, borderValue=(105, 110, 118))
        backlit = newly_shaved_glasses.copy()
        bg_mask = (backlit[:, :, 0] > 95) & (backlit[:, :, 2] < 130)
        backlit = np.clip(backlit.astype(np.float32) * 0.42 + 6.0, 0, 255).astype(np.uint8)
        backlit[bg_mask] = 232

        for label, probe_img in [("newly shaved + glasses", newly_shaved_glasses),
                                 ("newly shaved + glasses + warm tungsten + 18deg tilt", tilted_warm),
                                 ("newly shaved + glasses + backlit window", backlit)]:
            with self.subTest(condition=label):
                score = matcher.best_reference_score([bearded_enrolled], self.feature(probe_img), self.recognizer)
                self.assertGreaterEqual(score, 0.363 + 0.025)
