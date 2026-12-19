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
