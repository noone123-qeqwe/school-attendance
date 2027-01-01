"""Check that a real head followed the requested turns to the left and right.

The first frame looks straight ahead. The eyes and mouth corners of every later frame are
mapped back onto it. On a flat photo or screen the nose moves with them however it is
tilted. On a real head it sticks out, so it shifts sideways when the head turns.

Measured on 23 December 2026 with one person and one laptop webcam: a phone photo tilted
by hand never passed 0.20, and every one of eight real turns passed 0.55. This does not
stop a video of the person making the same turns in the same order, or a synthetic camera.
The page also hides each turn until a random moment, which a recording cannot follow.
"""
import math

import cv2
import numpy as np

MIN_SHIFT = 0.30
MAX_SHIFT = 2.5
MAX_FRONT_OFFSET = 0.22
# A turned face matches a frontal one less well. This only rejects somebody else's head:
# the frontal samples of the same scan still have to pass the full match threshold.
MIN_TURNED_MATCH = 0.20
DETECTION_SCORE = 0.70
TURNS = 3
MAX_PICTURES = 3


def nose_shift(front, turned):
    """Sideways nose movement in eye distances. Positive is the person's own left."""
    plane = [0, 1, 3, 4]
    source = np.c_[front[plane], np.ones(4)]
    mapping = np.linalg.lstsq(source, turned[plane], rcond=None)[0]
    moved = turned[2] - np.r_[front[2], 1.0] @ mapping
    eyes = turned[1] - turned[0]
    length = float(np.hypot(*eyes))
    front_length = float(np.hypot(*(front[1] - front[0])))
    if length < 6 or front_length < 24:
        raise ValueError("LIVE_FACE_TOO_SMALL")
    value = float(moved @ eyes) / length ** 2
    if not math.isfinite(value):
        raise ValueError("LIVE_IMAGE_QUALITY")
    return value


def _find_face(source, detector, state, m):
    image = m._decode_image(source, "LIVE")
    height, width = image.shape[:2]
    max_side = max(width, height)
    scale = min(1.0, 640.0 / max_side)
    faces = m._detect_at_scale(image, detector, scale, width, height, state)
    if faces is None or len(faces) == 0:
        lifted = getattr(m, "_lift_low_light_detection_image", lambda _: None)(image)
        if lifted is not None:
            faces = m._detect_at_scale(lifted, detector, scale, width, height, state)
    if faces is None or len(faces) == 0:
        faces = m._detect_at_scale(image, detector, scale, width, height, state, denoise=True)
    if faces is None or len(faces) == 0:
        shadow_balanced = getattr(m, "_shadow_balanced_detection_image", lambda _: None)(image)
        if shadow_balanced is not None:
            for target_side in (640.0, 480.0, 352.0):
                sc = min(1.0, target_side / max_side)
                cand = m._detect_at_scale(shadow_balanced, detector, sc, width, height, state)
                if cand is not None and len(cand) > 0:
                    faces = cand
                    scale = sc
                    break
    if faces is None or len(faces) == 0:
        raise ValueError("LIVE_FACE_NOT_FOUND")
    if len(faces) != 1:
        raise ValueError("LIVE_MULTIPLE_FACES")
    face = m._unscale_face(faces[0], scale)
    if len(face) != 15 or not np.isfinite(face).all():
        raise ValueError("LIVE_FACE_NOT_FOUND")
    return image, face


def _judge_picture(source, turn, front, known, detector, state, recognizer, m):
    """Return (shift, match, passed) for one picture. A poor picture only fails itself."""
    try:
        image, face = _find_face(source, detector, state, m)
        shift = nose_shift(front, np.asarray(face[4:14], dtype=np.float64).reshape(5, 2))
        if not MIN_SHIFT <= (shift if turn == "left" else -shift) <= MAX_SHIFT:
            return round(shift, 3), None, False
        feature = m._checked_feature(recognizer, recognizer.alignCrop(image, face))
    except ValueError:
        return None, None, False
    match = m.best_reference_score(known, feature, recognizer, frontal=False)
    return round(shift, 3), round(match, 3), match >= MIN_TURNED_MATCH


def run(req, runtime, m):
    turns, front_b64, pictures = req.get("turns"), req.get("front_b64"), req.get("turns_b64")
    threshold = float(req.get("threshold", 0))
    if (not isinstance(turns, list) or len(turns) != TURNS or set(turns) != {"left", "right"}
            or not isinstance(pictures, list) or len(pictures) != TURNS or not 0 < threshold <= 1
            or not all(isinstance(group, list) and 1 <= len(group) <= MAX_PICTURES for group in pictures)):
        return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
    every = [front_b64, *(item for group in pictures for item in group)]
    if len(set(every)) != len(every):
        raise ValueError("LIVENESS_FAILED")
    front_source = m._decode_b64_bytes(front_b64, "LIVE")
    sources = [[m._decode_b64_bytes(item, "LIVE") for item in group] for group in pictures]
    detector, state = runtime.detector(req["detector_model"])
    recognizer = runtime.recognizer(req["recognizer_model"])
    references, _ = m._resolve_references(
        req.get("reference_embeddings"), m._extract_sources(req, "references_b64", "reference_paths", "PROFILE"),
        detector, recognizer, state, False)

    # Turned faces score lower than the frontal limit. Other checks share this detector.
    detector.setScoreThreshold(DETECTION_SCORE)
    try:
        image, face = _find_face(front_source, detector, state, m)
        if abs(m.pose_offset(face)) > MAX_FRONT_OFFSET:
            raise ValueError("LIVE_POSE_MISMATCH")
        feature = m._checked_feature(recognizer, recognizer.alignCrop(image, face))
        if m.best_reference_score(references, feature, recognizer) < threshold:
            return {"ok": False, "code": "BIOMETRIC_MISMATCH"}, 0
        front = np.asarray(face[4:14], dtype=np.float64).reshape(5, 2)
        shifts, matches, passed = [], [], []
        # One good picture is enough for a turn: the others are often blurred or taken too early or late.
        for turn, group in zip(turns, sources):
            judged = []
            for source in group:
                judged.append(_judge_picture(source, turn, front, [feature, *references], detector, state, recognizer, m))
                if judged[-1][2]:
                    break
            shifts.append([item[0] for item in judged])
            matches.append([item[1] for item in judged])
            passed.append(any(item[2] for item in judged))
    finally:
        detector.setScoreThreshold(0.9)
    return {"ok": all(passed), "code": "HEAD_TURNS_PASSED" if all(passed) else "HEAD_TURN_FAILED",
            "shifts": shifts, "matches": matches}, 0
