"""Check that a real head followed the requested left and right turns.

The first frame looks straight ahead. The eyes and mouth corners of every later frame are
mapped back onto it. On a flat photo or screen the nose moves with them however it is
tilted. On a real head it sticks out, so it shifts sideways when the head turns.

Measured on 23 December 2026 with one person and one laptop webcam: a phone photo tilted
by hand never passed 0.20, and every one of eight real turns passed 0.55. This does not
stop a video of the person making the same turns, or a synthetic camera.
"""
import math

import cv2
import numpy as np

MIN_SHIFT = 0.30
MAX_SHIFT = 2.5
MAX_FRONT_OFFSET = 0.18
# A turned face matches a frontal one less well. This only rejects somebody else's head:
# the frontal samples of the same scan still have to pass the full match threshold.
MIN_TURNED_MATCH = 0.20
DETECTION_SCORE = 0.70
TURNS = 3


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
    scale = min(1.0, 640.0 / max(width, height))
    faces = m._detect_at_scale(image, detector, scale, width, height, state)
    if faces is None or len(faces) == 0:
        faces = m._detect_at_scale(image, detector, scale, width, height, state, denoise=True)
    if faces is None or len(faces) == 0:
        raise ValueError("LIVE_FACE_NOT_FOUND")
    if len(faces) != 1:
        raise ValueError("LIVE_MULTIPLE_FACES")
    face = m._unscale_face(faces[0], scale)
    if len(face) != 15 or not np.isfinite(face).all():
        raise ValueError("LIVE_FACE_NOT_FOUND")
    return image, face


def run(req, runtime, m):
    turns, frames = req.get("turns"), req.get("frames_b64")
    threshold = float(req.get("threshold", 0))
    if (not isinstance(turns, list) or len(turns) != TURNS or not set(turns) <= {"left", "right"}
            or not isinstance(frames, list) or len(frames) != TURNS + 1 or not 0 < threshold <= 1):
        return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
    if len(set(frames)) != len(frames):
        raise ValueError("LIVENESS_FAILED")
    sources = [m._decode_b64_bytes(item, "LIVE") for item in frames]
    detector, state = runtime.detector(req["detector_model"])
    recognizer = runtime.recognizer(req["recognizer_model"])
    references, _ = m._resolve_references(
        req.get("reference_embeddings"), m._extract_sources(req, "references_b64", "reference_paths", "PROFILE"),
        detector, recognizer, state, False)

    # Turned faces score lower than the frontal limit. Other checks share this detector.
    detector.setScoreThreshold(DETECTION_SCORE)
    try:
        found = [_find_face(source, detector, state, m) for source in sources]
    finally:
        detector.setScoreThreshold(0.9)
    points = [np.asarray(face[4:14], dtype=np.float64).reshape(5, 2) for _, face in found]
    if abs(m.pose_offset(found[0][1])) > MAX_FRONT_OFFSET:
        raise ValueError("LIVE_POSE_MISMATCH")
    shifts = [nose_shift(points[0], turned) for turned in points[1:]]
    out = {"ok": False, "code": "HEAD_TURN_FAILED", "shifts": [round(value, 3) for value in shifts]}
    for turn, value in zip(turns, shifts):
        toward = value if turn == "left" else -value
        if not MIN_SHIFT <= toward <= MAX_SHIFT:
            return out, 0

    features = [m._checked_feature(recognizer, recognizer.alignCrop(image, face)) for image, face in found]
    if m.best_reference_score(references, features[0], recognizer) < threshold:
        return dict(out, code="BIOMETRIC_MISMATCH"), 0
    matches = [m.best_reference_score([features[0], *references], turned, recognizer) for turned in features[1:]]
    out["matches"] = [round(value, 3) for value in matches]
    if min(matches) < MIN_TURNED_MATCH:
        return dict(out, code="LIVE_FRAME_INCONSISTENT"), 0
    return dict(out, ok=True, code="HEAD_TURNS_PASSED"), 0
