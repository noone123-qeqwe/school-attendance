"""Controlled fixtures exercise the protocol. They do not measure biometric accuracy."""
import base64
import json
import unittest
from unittest.mock import Mock, patch

import scripts.match_profile_face as m


@unittest.skipUnless(m.np is not None and hasattr(m.cv2, "calcOpticalFlowPyrLK"), "Requires OpenCV and NumPy")
class FrontalMatcherTests(unittest.TestCase):
    def setUp(self):
        self.runtime = Mock()
        self.runtime.detector.return_value = (object(), [None])
        self.rec = self.runtime.recognizer.return_value
        self.rec.feature.return_value = m.np.ones((1, 128), dtype="float32")
        self.rec.match.return_value = .75
        self.req = dict(mode="attendance", poses=["front"] * 5,
                        detector_model="detector", recognizer_model="recognizer",
                        pad_model="pad", pad_threshold=.90, threshold=.363,
                        reference_embeddings=[m.encode_embedding(self.rec.feature.return_value)],
                        frames_b64=[base64.b64encode(bytes([i])).decode() for i in range(5)])
        self.images = m.np.random.default_rng(42).integers(0, 255, (5, 112, 112, 3), dtype="uint8")

    def components(self, data, *_):
        i = data[0]
        image = self.images[i]
        gray = m.cv2.cvtColor(image, m.cv2.COLOR_BGR2GRAY)
        return (0., .55), (.5, .5, .4, .5), image, image, gray, [25, 65, 45, 50, 48][i]

    def execute(self, request=None, pad=.97, motion=.5):
        with patch.object(m, "_frontal_frame", side_effect=self.components), \
             patch.object(m, "_score_pad_crop", return_value=pad), \
             patch.object(m, "_local_motion", return_value=motion):
            result, _ = m.handle_request(self.req if request is None else request, self.runtime)
            return result

    def enroll(self):
        return dict(self.req, mode="enroll_frontal", frames_b64=self.req["frames_b64"][:3])

    def test_enrollment_selects_sharpest_primary_and_retains_validated_multi_sample_embeddings(self):
        embs = [m.np.full((1, 128), float(i + 1), dtype="float32") for i in range(3)]
        self.rec.feature.side_effect = embs
        out = self.execute(self.enroll())
        self.assertTrue(out["valid"] and out["liveness_passed"])
        self.assertEqual(out["reference_index"], 1)
        self.assertEqual(len(out["computed_reference_embeddings"]), 3)
        self.assertEqual(out["computed_reference_embeddings"][0], m.encode_embedding(embs[1]))
        self.assertEqual(self.rec.match.call_count, 3)
        self.rec.feature.side_effect = None
        self.rec.match.side_effect = [.99, .2, .98]
        self.assertEqual(self.execute(self.enroll())["code"], "PROFILE_IDENTITY_MISMATCH")

    def test_a_confirmed_twin_adds_the_distance_between_both_faces(self):
        self.assertNotIn("twin_margin", self.execute())
        self.assertIn("adaptive_live_embedding", self.execute())
        rival = m.encode_embedding(m.np.full((1, 128), 2., dtype="float32"))
        with patch.object(m, "best_reference_score", side_effect=lambda refs, *_: .6 if float(refs[0].flat[0]) == 2. else .75):
            out = self.execute(dict(self.req, rival_embeddings=[rival]))
        self.assertEqual(out["code"], "MATCH")
        self.assertAlmostEqual(out["twin_margin"], .15)
        self.assertNotIn("adaptive_live_embedding", out)

    def test_liveness_must_pass_before_identity(self):
        for req in [self.req, self.enroll()]:
            for score, code in [(.1, "LIVENESS_FAILED"), (.899, "LIVENESS_UNCERTAIN")]:
                self.assertEqual(self.execute(req, pad=score)["code"], code)
            self.assertEqual(self.execute(req, motion=None)["code"], "LIVENESS_UNCERTAIN")
            self.assertEqual(self.execute(req, motion=.09)["code"], "LIVENESS_MOTION_INSUFFICIENT")
            self.assertEqual(self.execute(dict(req, pad_model=None))["code"], "MATCHER_UNAVAILABLE")
        self.rec.feature.assert_not_called()

    def test_thresholds_and_weakest_frame_are_preserved(self):
        for score, code in [(.362, "BIOMETRIC_MISMATCH"), (.363, "IDENTITY_UNCERTAIN"),
                            (.38799, "IDENTITY_UNCERTAIN"), (.388, "MATCH")]:
            self.rec.match.return_value = score
            result = self.execute(pad=.90)
            self.assertEqual(result["code"], code)
            self.assertEqual(result["match"], code == "MATCH")
        self.rec.match.side_effect = [.9, .9, .23] + [.9] * 12
        self.assertFalse(self.execute()["match"])

    def test_exposure_recheck_can_only_veto_and_cannot_promote_a_weak_pair(self):
        for req in [self.req, self.enroll()]:
            with patch.object(m, "_exposure_matched_motion", return_value=.19):
                self.assertEqual(self.execute(req, motion=.30)["code"], "LIVENESS_MOTION_INSUFFICIENT")
            with patch.object(m, "_exposure_matched_motion", return_value=.35) as recheck:
                self.assertEqual(self.execute(req, motion=.19)["code"], "LIVENESS_MOTION_INSUFFICIENT")
                recheck.assert_not_called()
        self.rec.match.assert_not_called()

    def test_untrackable_or_invalid_model_outputs_do_not_generate_credentials(self):
        gray = self.images[0][:, :, 0]
        with patch.object(m.cv2, "calcOpticalFlowPyrLK", return_value=(None, None, None)):
            self.assertIsNone(m._local_motion(gray, gray))
        for output in [m.np.zeros((1, 128)), m.np.ones((2, 64)), m.np.full((1, 128), 1e30, dtype="float32")]:
            self.rec.feature.return_value = output
            self.assertEqual(self.execute(self.enroll())["code"], "EMBEDDING_GENERATION_FAILED")
        for face in [[0.] * 14, [0.] * 14 + [float('nan')], [0.] * 14 + [1.1], [float('nan')] * 14 + [.95]]:
            with patch.object(m, "_detect_at_scale", return_value=[m.np.array(face)]):
                with self.assertRaisesRegex(ValueError, "LIVE_FACE_NOT_FOUND"):
                    m.detect_primary_face(self.images[0], object(), "LIVE")

    def test_peer_policy_stays_separate(self):
        self.rec.match.return_value = .375
        self.assertFalse(self.execute()["match"])
        out = self.execute(dict(self.req, mode="peer_snap", challenge="front"))
        self.assertTrue(out["match"] and out["liveness_passed"])
        self.assertEqual(out["frame_count"], 5)

    def test_chunked_and_full_verify_agree_without_reprocessing(self):
        raw = self.req["frames_b64"]
        full = self.execute()
        self.rec.feature.reset_mock()
        chunk = self.execute(dict(self.req, mode="extract_samples", frames_by_index={"0": raw[0], "1": raw[1]}))
        self.assertTrue(chunk["ok"])
        cached = json.loads(json.dumps(chunk["samples"]))
        req = dict(self.req, frames_by_index={str(i): raw[i] for i in range(2, 5)}, precomputed_samples=cached)
        del req["frames_b64"]
        self.assertEqual(self.execute(req), full)
        self.assertEqual(self.rec.feature.call_count, 5)
        del req["frames_by_index"]["4"]
        self.assertFalse(self.execute(req)["match"])
        req["frames_by_index"]["4"] = raw[4]
        cached["0"]["pad_score"] = .89
        self.assertFalse(self.execute(req)["match"])

    def test_compare_mode_enforces_identity_uncertainty_band(self):
        with patch.object(m, "face_feature", return_value=(self.rec.feature.return_value, (.5, .5, .4, .5))):
            for score, expected_code, expected_match in [
                (.362, "BIOMETRIC_MISMATCH", False),
                (.363, "IDENTITY_UNCERTAIN", False),
                (.3879, "IDENTITY_UNCERTAIN", False),
                (.388, "MATCH", True),
            ]:
                self.rec.match.return_value = score
                res, _ = m.handle_request(
                    dict(self.req, mode="compare", frames_b64=[self.req["frames_b64"][0]]),
                    self.runtime,
                )
                self.assertEqual(res["code"], expected_code)
                self.assertIs(res["match"], expected_match)

    def test_truncated_jpeg_and_blurry_noise_bypass_are_rejected(self):
        ok, valid_jpg = m.cv2.imencode(".jpg", self.images[0])
        self.assertTrue(ok)
        raw = valid_jpg.tobytes()
        truncated = raw[: max(10, len(raw) // 2)]
        self.assertFalse(m._has_valid_jpeg_eoi(truncated))
        with self.assertRaisesRegex(ValueError, "LIVE_IMAGE_UNREADABLE"):
            m._decode_image(truncated, "LIVE")

        # Synthesize a severely blurred gray face crop with added pixel noise so raw
        # Laplacian variance exceeds 18 while denoised structural detail stays < 15.
        rng = m.np.random.default_rng(7)
        base = m.np.full((112, 112, 3), 128, dtype=m.np.uint8)
        noisy_blur = m.np.clip(base.astype(m.np.int16) + rng.normal(0, 7, base.shape), 0, 255).astype(m.np.uint8)
        raw_var = float(m.cv2.Laplacian(m.cv2.cvtColor(noisy_blur, m.cv2.COLOR_BGR2GRAY), m.cv2.CV_64F).var())
        self.assertGreater(raw_var, 18.0)
        with self.assertRaisesRegex(ValueError, "PROFILE_IMAGE_BLURRY"):
            m._validate_aligned_crop(noisy_blur, "PROFILE")

    def test_missing_duplicate_or_invalid_evidence_fails_closed(self):
        for frames in (self.req["frames_b64"][:1], self.req["frames_b64"][:4], ["QQ=="] * 5):
            self.assertFalse(self.execute(dict(self.req, frames_b64=frames))["match"])
        self.rec.feature.return_value[:] = m.np.nan
        self.assertFalse(self.execute()["match"])
        self.assertFalse(self.execute(self.enroll())["valid"])

    def test_temporal_filter_rejects_repeated_and_planar_texture(self):
        # Generated texture only. No real identities or enrollment images.
        image = m.cv2.cvtColor(self.images[0], m.cv2.COLOR_BGR2GRAY)
        def sample(gray):
            return (0., .55), (.48, .5, .4, .5), .99, None, gray, None
        with self.assertRaisesRegex(ValueError, "LIVENESS_FAILED"):
            m.check_frontal_sequence([sample(image)] * 3)
        with self.assertRaisesRegex(ValueError, "LIVENESS_(UNCERTAIN|MOTION_INSUFFICIENT)"):
            m.check_frontal_sequence([sample(m.np.roll(image, i, axis=1)) for i in range(3)])

    def test_alignment_rejects_blank_eye_region_or_severe_blur(self):
        for code, image in [("LIVE_FACE_OBSTRUCTED", self.images[0].copy()),
                            ("LIVE_IMAGE_BLURRY", m.np.full_like(self.images[0], 110))]:
            if code == "LIVE_FACE_OBSTRUCTED":
                image[44:60, 25:50] = 0
            with patch.object(m, "inspect_attendance_frame", return_value=(
                    (0., .55), (.5, .5, .44, .48), None, image, None)):
                with self.assertRaisesRegex(ValueError, code):
                    m._frontal_frame(None, None, None, None)

    def test_canonical_oval_geometry_matches_live_bounds_and_rejects_outside_faces(self):
        # 16:9 landscape, 9:16 portrait, and 1:1 square preserve natural 1.28 oval aspect.
        for w, h in [(1280, 720), (720, 1280), (640, 640), (480, 640)]:
            ocx, ocy, rx, ry = m.oval_bounds(w, h)
            self.assertEqual((ocx, ocy), (0.5, 0.5))
            self.assertAlmostEqual((ry * 2 * h) / (rx * 2 * w), 1.28, places=2)
        # Centered face inside 640x640 oval passes.
        self.assertTrue(m.face_in_oval(200, 170, 240, 300, 640, 640))
        # Face shifted outside left/right/top/bottom of oval fails strictly.
        self.assertFalse(m.face_in_oval(340, 170, 240, 300, 640, 640))
        self.assertFalse(m.face_in_oval(40, 170, 240, 300, 640, 640))
        self.assertFalse(m.face_in_oval(200, 10, 240, 300, 640, 640))
        self.assertFalse(m.face_in_oval(200, 340, 240, 300, 640, 640))
        # Landmark protruding outside oval fails even if box is marginal.
        bad_lm = [200, 170, 240, 300, 50, 320, 360, 280, 320, 320, 290, 390, 350, 390, 0.99]
        self.assertFalse(m.face_in_oval(200, 170, 240, 300, 640, 640, face=bad_lm))

    def test_followed_faces_pass_off_centre_but_not_at_the_edge_or_at_a_bad_distance(self):
        def verdict(cx, cy, w, h, width=1280, height=720):
            x, y = cx * width - w / 2, cy * height - h / 2
            marks = [x + w * .3, y + h * .35, x + w * .7, y + h * .35, x + w * .5, y + h * .55,
                     x + w * .35, y + h * .78, x + w * .65, y + h * .78]
            face = [x, y, w, h, *marks, .95]
            image = m.np.full((height, width, 3), 120, dtype="uint8")
            with patch.object(m, "_decode_image", return_value=image), \
                 patch.object(m, "detect_primary_face", return_value=(m.np.array(face, dtype="float32"), width, height)), \
                 patch.object(m, "_inner_face_tone_stats", side_effect=RuntimeError("positioned")):
                try:
                    m.inspect_attendance_frame(b"x", None, None)
                except (RuntimeError, ValueError) as error:
                    return str(error)

        self.assertEqual(verdict(.5, .5, 250, 330), "positioned")
        self.assertEqual(verdict(.28, .5, 250, 330), "positioned")
        self.assertEqual(verdict(.74, .55, 250, 330), "positioned")
        self.assertEqual(verdict(.12, .5, 250, 330), "LIVE_FACE_POSITION")
        self.assertEqual(verdict(.05, .5, 250, 330), "LIVE_FACE_POSITION")
        # The forehead needed by the anti-spoof crop would be cut off.
        self.assertEqual(verdict(.28, .27, 250, 340), "LIVE_FACE_POSITION")
        # Distance limits do not follow the face.
        self.assertEqual(verdict(.28, .5, 120, 160), "LIVE_FACE_TOO_SMALL")
        self.assertEqual(verdict(.5, .5, 560, 700), "LIVE_FACE_TOO_CLOSE")

    def test_specular_eyeglass_glare_detection_separates_glare_from_spoof_and_noise(self):
        # Uniform random noise should never trigger specular eye glare.
        noise_gray = m.cv2.cvtColor(self.images[0], m.cv2.COLOR_BGR2GRAY)
        self.assertEqual(m._has_specular_eye_glare(noise_gray), (False, False))

        # Face with moderate specular white glare patch on left lens and lower-face skin median ~125.
        glare_face = m.np.full((112, 112), 125, dtype=m.np.uint8)
        glare_face[46:57, 28:40] = 255
        severe, moderate = m._has_specular_eye_glare(glare_face)
        self.assertFalse(severe)
        self.assertTrue(moderate)

        # When moderate glare degrades PAD score into borderline range (0.72), return LIVE_FACE_GLARE.
        glare_bgr = m.cv2.cvtColor(glare_face, m.cv2.COLOR_GRAY2BGR)
        with patch.object(m, "_frontal_frame", return_value=((0., .55), (.5, .5, .4, .5), glare_bgr, glare_bgr, glare_face, 40.0)), \
             patch.object(m, "_score_pad_crop", return_value=0.72):
            with self.assertRaisesRegex(ValueError, "LIVE_FACE_GLARE"):
                m._frontal_sample(b"x", None, None, None, None, 0.90)

        # Severe white lens blowout triggers LIVE_FACE_GLARE directly.
        severe_face = m.np.full((112, 112), 120, dtype=m.np.uint8)
        severe_face[44:60, 24:52] = 255
        self.assertEqual(m._has_specular_eye_glare(severe_face), (True, True))

    def test_pad_score_uses_median_of_the_crop_stack(self):
        stack = m.np.zeros((3, 128, 128, 3), dtype="uint8")
        with patch.object(m, "_score_single_pad_crop", side_effect=[.99, .20, .93]):
            self.assertEqual(m._score_pad_crop(stack, None), .93)
        image = self.images[0]
        crops = m._pad_crops(m.cv2.resize(image, (480, 640)), 120., 300., 240., 330., 480, 640)
        self.assertEqual(crops.shape, (3, 128, 128, 3))

    def test_pad_crops_stay_on_the_detected_face(self):
        # Moving these crops up to the forehead made MN3 refuse most genuine, sharp phone
        # captures. Brightness encodes the row, so each crop's mean gives its centre.
        rows = m.np.linspace(130, 250, 640).astype("float32")
        image = m.np.repeat(m.np.repeat(rows[:, None], 480, axis=1)[:, :, None], 3, axis=2).astype("uint8")
        x, y, w, h = 120., 240., 240., 330.
        for crop in m._pad_crops(image, x, y, w, h, 480, 640):
            centre = (float(crop.mean()) - 130) / 120 * 639
            self.assertLess(abs(centre - (y + h / 2)), .06 * h)

    def test_sequence_pad_allows_single_mild_dip_while_enforcing_floor_and_median(self):
        # One mild indoor-noise dip (0.85) with median >= 0.90 and mean >= 0.87 passes.
        with patch.object(m, "_frontal_frame", side_effect=self.components), \
             patch.object(m, "_score_pad_crop", side_effect=[0.95, 0.85, 0.94]), \
             patch.object(m, "_local_motion", return_value=0.45):
            out, _ = m.handle_request(self.enroll(), self.runtime)
            self.assertTrue(out["valid"] and out["liveness_passed"])

        # Any single frame below the per-frame floor (0.78) fails closed with LIVENESS_UNCERTAIN.
        with patch.object(m, "_frontal_frame", side_effect=self.components), \
             patch.object(m, "_score_pad_crop", side_effect=[0.95, 0.74, 0.94]), \
             patch.object(m, "_local_motion", return_value=0.45):
            out, _ = m.handle_request(self.enroll(), self.runtime)
            self.assertFalse(out.get("valid", False))
            self.assertEqual(out["code"], "LIVENESS_UNCERTAIN")

        # Median below pad_threshold (0.89 < 0.90) fails closed even if all frames clear floor.
        with patch.object(m, "_frontal_frame", side_effect=self.components), \
             patch.object(m, "_score_pad_crop", side_effect=[0.88, 0.89, 0.95]), \
             patch.object(m, "_local_motion", return_value=0.45):
            out, _ = m.handle_request(self.enroll(), self.runtime)
            self.assertFalse(out.get("valid", False))
            self.assertEqual(out["code"], "LIVENESS_UNCERTAIN")

    def test_colored_ar_eyeglass_glare_classifies_borderline_pad_without_rejecting_passing_frames(self):
        # Skin-toned lower face (BGR = [110, 130, 155]) with green AR reflection patch on left lens.
        bgr = m.np.full((112, 112, 3), (110, 130, 155), dtype=m.np.uint8)
        bgr[46:57, 28:44] = (120, 185, 130)
        gray = m.cv2.cvtColor(bgr, m.cv2.COLOR_BGR2GRAY)
        severe, moderate = m._has_specular_eye_glare(gray, bgr)
        self.assertFalse(severe)
        self.assertTrue(moderate)

        # Borderline PAD (0.72) with AR lens glare classifies as LIVE_FACE_GLARE.
        with patch.object(m, "_frontal_frame", return_value=((0., .55), (.5, .5, .4, .5), bgr, bgr, gray, 40.0)), \
             patch.object(m, "_score_pad_crop", return_value=0.72):
            with self.assertRaisesRegex(ValueError, "LIVE_FACE_GLARE"):
                m._frontal_sample(b"x", None, None, None, None, 0.90)

        # Passing PAD (0.95) with AR lens glare is never falsely rejected.
        with patch.object(m, "_frontal_frame", return_value=((0., .55), (.5, .5, .4, .5), bgr, bgr, gray, 40.0)), \
             patch.object(m, "_score_pad_crop", return_value=0.95):
            sample = m._frontal_sample(b"x", None, None, None, None, 0.90)
            self.assertEqual(sample[2], 0.95)

    def test_consecutive_pair_fallback_accepts_blink_between_frames_1_and_2(self):
        samples = [
            ((0., .55), (.5, .5, .4, .5), .98, None, m.cv2.cvtColor(self.images[i], m.cv2.COLOR_BGR2GRAY), 50.0)
            for i in range(5)
        ]
        # Glare on frame 0 hides it from tracking. A blink in frame 2 still shows in both of its other pairs.
        with patch.object(m, "_local_motion", side_effect=[None, None, None, None, 0.45, 0.41, 0.03]), \
             patch.object(m, "_exposure_matched_motion", return_value=0.42):
            m.check_frontal_sequence(samples)

    def test_one_pair_above_the_motion_limit_is_not_corroborated_evidence(self):
        for count, readings in [(5, [.05, .26, .08, .07, .1, .12, .09]), (3, [.12, .14, .45])]:
            samples = [((0., .55), (.5, .5, .4, .5), .98, None, self.images[i][:, :, 0], 50.) for i in range(count)]
            with patch.object(m, "_local_motion", side_effect=readings), \
                 patch.object(m, "_exposure_matched_motion", return_value=.42), \
                 self.assertRaisesRegex(ValueError, "LIVENESS_MOTION_INSUFFICIENT"):
                m.check_frontal_sequence(samples)

    def test_recent_look_must_match_the_enrolled_scan_not_an_earlier_recent_look(self):
        enrolled, recent, live = (m.np.full((1, 128), v, dtype="float32") for v in (1., 2., 3.))
        self.rec.feature.return_value = live
        req = dict(self.req, reference_embeddings=[m.encode_embedding(v) for v in (enrolled, recent)],
                   enrolled_reference_count=1)
        for own_score, refreshed in [(.45, False), (.80, True)]:
            self.rec.match.side_effect = lambda a, b, _: own_score if a[0, 0] == 1 else .95
            out = self.execute(req)
            self.assertTrue(out["match"])
            self.assertEqual("adaptive_live_embedding" in out, refreshed)
        for bad in (0, 3, "1"):
            self.assertEqual(self.execute(dict(req, enrolled_reference_count=bad))["code"], "MATCHER_UNAVAILABLE")

    def test_low_light_detection_focus_pad_and_haircut_lighting_normalization(self):
        # 1. Haircut/background invariance: outer top crown (dark bangs vs bright buzz-cut wall)
        # must leave inner-core luminance normalization nearly identical.
        base = m.np.full((112, 112, 3), (95, 115, 138), dtype=m.np.uint8)
        dark_bangs = base.copy()
        dark_bangs[:22, :] = 12
        bright_top = base.copy()
        bright_top[:22, :] = 232
        norm_dark = m.cv2.cvtColor(m.normalize_face_lighting(dark_bangs), m.cv2.COLOR_BGR2GRAY)
        norm_bright = m.cv2.cvtColor(m.normalize_face_lighting(bright_top), m.cv2.COLOR_BGR2GRAY)
        self.assertLess(abs(float(norm_dark[26:98, 20:92].mean()) - float(norm_bright[26:98, 20:92].mean())), 2.5)

        # 2. Dim sharp aligned crop (mean ~42) passes low-light contrast-compensated focus,
        # while noisy uniform dark blur still fails closed with LIVE_IMAGE_BLURRY.
        yy, xx = m.np.mgrid[0:112, 0:112]
        pattern = (38 + 14 * m.np.sin(xx / 2.2) * m.np.cos(yy / 2.2)).astype(m.np.uint8)
        sharp_dim = m.cv2.cvtColor(pattern, m.cv2.COLOR_GRAY2BGR)
        gray_dim, focus_dim = m._validate_aligned_crop(sharp_dim, "LIVE")
        self.assertEqual(gray_dim.shape, (112, 112))
        self.assertGreaterEqual(focus_dim, 18.0)

        rng = m.np.random.default_rng(11)
        noisy_dim_blur = m.np.clip(
            m.np.full((112, 112, 3), 42, dtype=m.np.int16) + rng.normal(0, 5, (112, 112, 3)),
            0, 255
        ).astype(m.np.uint8)
        with self.assertRaisesRegex(ValueError, "LIVE_IMAGE_BLURRY"):
            m._validate_aligned_crop(noisy_dim_blur, "LIVE")

        # 3. _normalize_pad_exposure lifts under-exposed crops while leaving bright crops untouched.
        dim_crop = m.np.full((128, 128, 3), 52, dtype=m.np.uint8)
        lifted_crop = m._normalize_pad_exposure(dim_crop)
        self.assertGreater(float(lifted_crop.mean()), 100.0)
        bright_crop = m.np.full((128, 128, 3), 140, dtype=m.np.uint8)
        self.assertTrue(m.np.array_equal(m._normalize_pad_exposure(bright_crop), bright_crop))

        # 4. High-confidence match emits adaptive_live_embedding; borderline match does not.
        self.rec.match.return_value = 0.72
        strong = self.execute(pad=0.96)
        self.assertTrue(strong["match"])
        self.assertIn("adaptive_live_embedding", strong)

        self.rec.match.return_value = 0.40
        borderline = self.execute(pad=0.96)
        self.assertTrue(borderline["match"])
        self.assertNotIn("adaptive_live_embedding", borderline)

    def test_multi_camera_quality_adaptation_and_pad_early_consensus(self):
        # 1. _pad_crops handles both HD (>260px) and compact SD (<100px) face regions cleanly.
        hd_img = m.cv2.resize(self.images[0], (1280, 720))
        hd_crops = m._pad_crops(hd_img, 420., 160., 320., 400., 1280, 720)
        self.assertEqual(hd_crops.shape, (3, 128, 128, 3))
        sd_img = m.cv2.resize(self.images[0], (360, 288))
        sd_crops = m._pad_crops(sd_img, 120., 60., 84., 104., 360, 288)
        self.assertEqual(sd_crops.shape, (3, 128, 128, 3))

        # 2. Early-consensus skips redundant 3rd PAD forward pass on unambiguous genuine or spoof frames.
        stack = m.np.zeros((3, 128, 128, 3), dtype="uint8")
        with patch.object(m, "_score_single_pad_crop", side_effect=[0.98, 0.97, 0.99]) as single:
            self.assertAlmostEqual(m._score_pad_crop(stack, None), 0.975, places=4)
            self.assertEqual(single.call_count, 2)
        with patch.object(m, "_score_single_pad_crop", side_effect=[0.04, 0.05, 0.03]) as single:
            self.assertAlmostEqual(m._score_pad_crop(stack, None), 0.045, places=4)
            self.assertEqual(single.call_count, 2)
        with patch.object(m, "_score_single_pad_crop", side_effect=[0.99, 0.20, 0.93]) as single:
            self.assertEqual(m._score_pad_crop(stack, None), 0.93)
            self.assertEqual(single.call_count, 3)

        # 3. Upsample blur compensation accepts sharp upsampled SD webcam crops (68px -> 112px)
        # while still rejecting the exact same low-variance pixels when native resolution is >= 112px
        # and rejecting flat blur at any resolution.
        yy, xx = m.np.mgrid[0:112, 0:112]
        soft_sd = (115 + 16 * m.np.sin(xx / 2.1) * m.np.cos(yy / 2.1)).astype(m.np.uint8)
        soft_sd_bgr = m.cv2.cvtColor(soft_sd, m.cv2.COLOR_GRAY2BGR)
        with self.assertRaisesRegex(ValueError, "LIVE_IMAGE_BLURRY"):
            m._validate_aligned_crop(soft_sd_bgr, "LIVE", native_face_dim=140.0)
        gray_sd, focus_sd = m._validate_aligned_crop(soft_sd_bgr, "LIVE", native_face_dim=68.0)
        self.assertEqual(gray_sd.shape, (112, 112))
        self.assertGreaterEqual(focus_sd, 18.0)
        flat_blur = m.np.full((112, 112, 3), 115, dtype=m.np.uint8)
        with self.assertRaisesRegex(ValueError, "LIVE_IMAGE_BLURRY"):
            m._validate_aligned_crop(flat_blur, "LIVE", native_face_dim=68.0)

    def test_newly_shaved_and_bearded_upper_face_anchor_and_ambient_cast_normalization(self):
        # 1. Shaving a full dark beard vs growing a beard (rows 74..112) must leave upper-mid skin
        # luminance normalization invariant so facial hair changes never shift eye/cheek gamma.
        base = m.np.full((112, 112, 3), (105, 128, 154), dtype=m.np.uint8)
        bearded = base.copy()
        bearded[74:, :] = 16
        newly_shaved = base.copy()
        newly_shaved[74:, :] = (112, 136, 164)
        norm_bearded = m.cv2.cvtColor(m.normalize_face_lighting(bearded), m.cv2.COLOR_BGR2GRAY)
        norm_shaved = m.cv2.cvtColor(m.normalize_face_lighting(newly_shaved), m.cv2.COLOR_BGR2GRAY)
        self.assertLess(abs(float(norm_bearded[30:74, 22:90].mean()) - float(norm_shaved[30:74, 22:90].mean())), 2.0)

        # 2. _inner_face_tone_stats does not penalize a well-lit face with a dark beard.
        beard_gray = m.cv2.cvtColor(bearded, m.cv2.COLOR_BGR2GRAY)
        _, eff_mean, _ = m._inner_face_tone_stats(beard_gray)
        self.assertGreater(eff_mean, 115.0)

        # 3. Extreme warm tungsten and cool blue screen ambient casts are damped toward plausible chroma.
        warm = m.np.clip(base.astype(m.np.float32) * m.np.array([0.58, 1.0, 1.42]), 0, 255).astype(m.np.uint8)
        cool = m.np.clip(base.astype(m.np.float32) * m.np.array([1.42, 1.0, 0.62]), 0, 255).astype(m.np.uint8)
        raw_warm_b = float(m.cv2.cvtColor(warm, m.cv2.COLOR_BGR2LAB)[:, :, 2].mean())
        norm_warm_b = float(m.cv2.cvtColor(m.normalize_face_lighting(warm), m.cv2.COLOR_BGR2LAB)[:, :, 2].mean())
        raw_cool_b = float(m.cv2.cvtColor(cool, m.cv2.COLOR_BGR2LAB)[:, :, 2].mean())
        norm_cool_b = float(m.cv2.cvtColor(m.normalize_face_lighting(cool), m.cv2.COLOR_BGR2LAB)[:, :, 2].mean())
        self.assertLess(abs(norm_warm_b - norm_cool_b), abs(raw_warm_b - raw_cool_b) * 0.72)

    def test_natural_handheld_pose_roll_and_arms_length_distance_pass_while_extremes_fail(self):
        # 1. ~21.5 deg handheld phone roll (dy / eye_length ~= 0.37) passes landmark geometry;
        # extreme 29 deg roll (dy / eye_length ~= 0.48) fails with LIVE_POSE_MISMATCH.
        ok_roll = [100, 100, 240, 300, 160, 190, 260, 230, 205, 255, 175, 310, 235, 330, 0.96]
        yaw_r, pitch_r = m._check_landmark_geometry(ok_roll, 100, 100, 240, 300, "LIVE")
        self.assertTrue(abs(yaw_r) < 0.23 and 0.28 <= pitch_r <= 0.80)
        bad_roll = [100, 100, 240, 300, 160, 180, 250, 230, 205, 255, 175, 310, 235, 330, 0.96]
        with self.assertRaisesRegex(ValueError, "LIVE_POSE_MISMATCH"):
            m._check_landmark_geometry(bad_roll, 100, 100, 240, 300, "LIVE")

        # 2. Natural downward phone gaze (pitch=0.78) and slight yaw (0.21) pass _frontal_frame,
        # while excessive yaw (0.26) or downward pitch (0.84) fail closed.
        clean_img = self.images[0].copy()
        yy, xx = m.np.mgrid[0:112, 0:112]
        sharp = m.cv2.cvtColor((120 + 25 * m.np.sin(xx / 2.0) * m.np.cos(yy / 2.0)).astype(m.np.uint8), m.cv2.COLOR_GRAY2BGR)
        with patch.object(m, "inspect_attendance_frame", return_value=((0.21, 0.78), (0.5, 0.5, 0.42, 0.48), clean_img, sharp, None, 120.0)):
            pose_out = m._frontal_frame(b"x", None, None, None)[0]
            self.assertEqual(pose_out, (0.21, 0.78))
        for bad_pose in [(0.26, 0.55), (0.0, 0.84), (0.0, 0.24)]:
            with patch.object(m, "inspect_attendance_frame", return_value=(bad_pose, (0.5, 0.5, 0.42, 0.48), clean_img, sharp, None, 120.0)):
                with self.assertRaisesRegex(ValueError, "LIVE_POSE_MISMATCH"):
                    m._frontal_frame(b"x", None, None, None)

    def test_multi_frame_quality_weighted_fusion_rescues_single_blink_dip_and_blocks_splice_attack(self):
        # Construct 5 distinct orthogonal-plus-signal live embeddings so fusion cancels per-frame noise.
        rng = m.np.random.default_rng(91)
        ref_vec = m.np.zeros((1, 128), dtype=m.np.float32)
        ref_vec[0, 0] = 1.0
        live_vecs = []
        for idx, signal_w in enumerate([0.66, 0.65, 0.53, 0.64, 0.67]):
            v = m.np.zeros((1, 128), dtype=m.np.float32)
            v[0, 0] = signal_w
            v[0, 10 + idx] = m.math.sqrt(max(0.01, 1.0 - signal_w * signal_w)) * 0.25
            v[0, 1] = 0.70  # shared intra-session look (e.g. newly shaved + glasses)
            v /= float(m.np.linalg.norm(v))
            live_vecs.append(v)

        def real_cosine(a, b, _mode):
            af = m.np.asarray(a, dtype=m.np.float64).reshape(-1)
            bf = m.np.asarray(b, dtype=m.np.float64).reshape(-1)
            return float(m.np.dot(af, bf) / (m.np.linalg.norm(af) * m.np.linalg.norm(bf)))

        self.rec.match.side_effect = real_cosine
        self.rec.feature.side_effect = lambda *_args, **_kw: live_vecs.pop(0)
        req = dict(self.req, reference_embeddings=[m.encode_embedding(ref_vec)])
        with patch.object(m, "distinct_score", side_effect=lambda a, b: real_cosine(a, b, 0)):
            live_copy = [v.copy() for v in live_vecs]
            out = self.execute(req)
            self.assertTrue(out["match"])
            self.assertEqual(out["code"], "MATCH")
            self.assertGreaterEqual(out["similarity"], 0.388)

            # Chunked and full verification must agree bit-for-bit on fused decision & score.
            live_vecs = [v.copy() for v in live_copy]
            raw = req["frames_b64"]
            chunk = self.execute(dict(req, mode="extract_samples", frames_by_index={"0": raw[0], "1": raw[1]}))
            self.assertTrue(chunk["ok"])
            chunk_req = dict(req, frames_by_index={str(i): raw[i] for i in range(2, 5)}, precomputed_samples=chunk["samples"])
            del chunk_req["frames_b64"]
            self.assertEqual(self.execute(chunk_req), out)

            # Splice attack (frame 2 is a different person scoring < per_frame_floor) must fail closed.
            impostor = m.np.zeros((1, 128), dtype=m.np.float32)
            impostor[0, 77] = 1.0
            spliced = [live_copy[0], live_copy[1], impostor, live_copy[3], live_copy[4]]
            live_vecs = [v.copy() for v in spliced]
            bad_out = self.execute(req)
            self.assertFalse(bad_out["match"])

        # Enrollment orders [sharpest, most_diverse_companion, remaining] using exactly 3 match calls.
        self.rec.feature.side_effect = [
            m.np.array([[1.0, 0.2] + [0.0] * 126], dtype=m.np.float32),
            m.np.array([[1.0, 0.0] + [0.0] * 126], dtype=m.np.float32),  # sharpest (index 1, focus 65)
            m.np.array([[0.8, 0.6] + [0.0] * 126], dtype=m.np.float32),  # most diverse from index 1!
        ]
        self.rec.match.reset_mock()
        self.rec.match.side_effect = real_cosine
        with patch.object(m, "distinct_score", side_effect=lambda a, b: real_cosine(a, b, 0)):
            enr_out = self.execute(self.enroll())
            self.assertTrue(enr_out["valid"])
            self.assertEqual(self.rec.match.call_count, 3)
            self.assertEqual(enr_out["reference_index"], 1)
            second_vec = m.decode_embedding(enr_out["computed_reference_embeddings"][1])
            self.assertAlmostEqual(float(second_vec[0, 1]), 0.6, places=4)

    def test_shadow_balanced_multiscale_detection_recovers_missed_face_and_preserves_bystander_veto(self):
        image = m.np.full((720, 960, 3), 120, dtype=m.np.uint8)
        before = image.copy()
        face = m.np.array([260, 210, 220, 290, 315, 310, 415, 310, 365, 370, 325, 435, 405, 435, 0.81], dtype=m.np.float32)

        class ShadowOnlyDetector:
            def __init__(self, count=1):
                self.threshold = 0.90
                self.count = count

            def setScoreThreshold(self, val):
                self.threshold = val

            def setInputSize(self, size):
                self.size = size

            def detect(self, seen):
                if self.threshold < 0.85 and max(self.size) <= 480:
                    sc = max(self.size) / 960.0
                    scaled = face.copy()
                    scaled[:14] *= sc
                    return 0, m.np.stack([scaled] * self.count)
                return 0, None

        det_single = ShadowOnlyDetector(1)
        found, w, h = m.detect_primary_face(image, det_single, "LIVE")
        self.assertEqual((w, h), (960, 720))
        self.assertEqual(det_single.threshold, 0.90)
        self.assertTrue(m.np.array_equal(image, before))
        m.np.testing.assert_allclose(found[:4], face[:4], rtol=1e-3, atol=1.5)

        det_multi = ShadowOnlyDetector(2)
        with self.assertRaisesRegex(ValueError, "LIVE_MULTIPLE_FACES"):
            m.detect_primary_face(image, det_multi, "LIVE")
        self.assertEqual(det_multi.threshold, 0.90)


class GrainyCameraDetectionTest(unittest.TestCase):
    """Heavy sensor grain is smoothed for face location only."""

    def _run(self, smoothed_faces):
        import numpy
        image = numpy.random.default_rng(5).integers(90, 170, (360, 640, 3), dtype=numpy.uint8)
        before = image.copy()

        class Detector:
            def setInputSize(self, size):
                pass

            def detect(self, seen):
                return 0, (None if numpy.array_equal(seen, before) else smoothed_faces)

        try:
            return m.detect_primary_face(image, Detector(), "LIVE")
        finally:
            self.assertTrue(numpy.array_equal(image, before))

    def test_locates_one_face_and_keeps_vetoes(self):
        import numpy
        face = numpy.array([200, 90, 180, 220, 250, 160, 330, 160, 290, 200, 260, 250, 320, 250, .93], dtype=numpy.float32)
        found, width, height = self._run(numpy.stack([face]))
        self.assertEqual((width, height), (640, 360))
        self.assertTrue(numpy.array_equal(found, face))
        with self.assertRaisesRegex(ValueError, "LIVE_MULTIPLE_FACES"):
            self._run(numpy.stack([face, face]))
        with self.assertRaisesRegex(ValueError, "LIVE_FACE_NOT_FOUND"):
            self._run(None)


class MatcherSpeedFastPathsTest(unittest.TestCase):
    """Fast-path short-circuits must preserve every anti-spoof, duplicate, and jump veto."""

    def test_context_pad_short_circuits_v1se_on_hard_spoof_below_floor_only(self):
        import numpy as np
        import face_context_liveness as ctx

        class CountingNet:
            def __init__(self, logits):
                self.logits = np.array(logits, dtype=np.float32)
                self.calls = 0

            def setInput(self, _blob):
                pass

            def forward(self):
                self.calls += 1
                return self.logits

        crop = np.full((80, 80, 3), 120, dtype=np.uint8)
        crops = {"v2": crop, "v1se": crop}

        # Hard spoof on v2 (< 0.35): v1se is skipped completely.
        v2_spoof = CountingNet([8.0, 0.0, 0.0])
        v1se_unused = CountingNet([0.0, 8.0, 0.0])
        pad_spoof = ctx.ContextPad({"v2": v2_spoof, "v1se": v1se_unused})
        score_spoof = pad_spoof.score(crops, hard_fail_below=0.35)
        self.assertLess(score_spoof, 0.05)
        self.assertEqual(v2_spoof.calls, 1)
        self.assertEqual(v1se_unused.calls, 0)

        # Passing v2 (>= 0.35): both v2 and v1se must run and min() decides.
        v2_real = CountingNet([0.0, 8.0, 0.0])
        v1se_real = CountingNet([0.0, 7.0, 0.0])
        pad_real = ctx.ContextPad({"v2": v2_real, "v1se": v1se_real})
        score_real = pad_real.score(crops, hard_fail_below=0.35)
        self.assertGreater(score_real, 0.90)
        self.assertEqual(v2_real.calls, 1)
        self.assertEqual(v1se_real.calls, 1)

    def test_sequence_motion_quorum_still_enforces_duplicate_and_jump_vetoes_on_tail_frames(self):
        import numpy as np
        from synthetic_face_fixture import render_face
        cv2 = m.cv2
        base = cv2.resize(cv2.cvtColor(render_face(), cv2.COLOR_BGR2GRAY), (112, 112))
        grays = []
        rng = np.random.default_rng(19)
        for i in range(5):
            g = base.copy()
            if i % 2 == 1:
                M = np.float32([[1, 0, 0], [0, 1, 2.5]])
                band = g[58:88, 28:84]
                g[58:88, 28:84] = cv2.warpAffine(band, M, (band.shape[1], band.shape[0]), borderMode=cv2.BORDER_REPLICATE)
            g = np.clip(g.astype(np.int16) + rng.integers(-3, 4, g.shape, dtype=np.int16), 0, 255).astype(np.uint8)
            grays.append(g)

        valid_samples = [((0.0, 0.5), (0.5, 0.5, 0.4, 0.5), 0.96, None, g, 50.0) for g in grays]
        m.check_frontal_sequence(valid_samples)

        # Duplicate tail frame 4 (identical to frame 1) must still fail with LIVENESS_FAILED.
        dup_tail = list(valid_samples)
        dup_tail[4] = ((0.0, 0.5), (0.5, 0.5, 0.4, 0.5), 0.96, None, grays[1].copy(), 50.0)
        with self.assertRaisesRegex(ValueError, "LIVENESS_FAILED"):
            m.check_frontal_sequence(dup_tail)

        # Box jump on tail frame 4 must still fail with LIVE_FRAME_INCONSISTENT.
        jump_tail = list(valid_samples)
        jump_tail[4] = ((0.0, 0.5), (0.72, 0.5, 0.4, 0.5), 0.96, None, grays[4], 50.0)
        with self.assertRaisesRegex(ValueError, "LIVE_FRAME_INCONSISTENT"):
            m.check_frontal_sequence(jump_tail)

    def test_configure_threads_supports_adaptive_mode(self):
        with unittest.mock.patch.dict(m.os.environ, {"FACE_MATCH_THREADS": "adaptive"}), \
             unittest.mock.patch.object(m, "cpu_capacity", return_value=2), \
             unittest.mock.patch.object(m.cv2, "setNumThreads") as set_threads:
            self.assertEqual(m.configure_threads(), 2)
            set_threads.assert_called_once_with(2)


