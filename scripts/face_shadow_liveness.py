"""Score camera frames with candidate anti-spoof models. Returns numbers only and decides nothing."""

import math

import cv2

from face_context_liveness import SCALES, context_crop, real_score, valid_models


def score_frame(m, source, detector, state, pad, nets):
    image = m._decode_image(source, "LIVE")
    face, width, height = m.detect_primary_face(image, detector, "LIVE", size_state=state, require_precise_landmarks=True)
    x, y, w, h = map(float, face[:4])
    gray = cv2.cvtColor(image[max(0, int(y)):math.ceil(y + h), max(0, int(x)):math.ceil(x + w)], cv2.COLOR_BGR2GRAY)
    out = {
        "width": width,
        "height": height,
        "face_width": round(w / width, 3),
        "brightness": round(float(gray.mean()), 1),
        "contrast": round(float(gray.std()), 1),
        "sharpness": round(float(m.scale_invariant_blur_variance(gray)), 1),
        "mn3": round(float(m._score_pad_crop(m._pad_crops(image, x, y, w, h, width, height), pad)), 4),
    }
    for name, net in nets.items():
        out[name] = round(real_score(net, context_crop(image, (x, y, w, h), SCALES[name])), 4)
    return out


def run(req, runtime, m):
    """`m` is the running matcher module, so frames are read exactly as in a real check."""
    frames = req.get("frames_by_index")
    models = req.get("shadow_models")
    if (not isinstance(frames, dict) or not 1 <= len(frames) <= 5
            or not valid_models(models)):
        return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
    detector, state = runtime.detector(req["detector_model"])
    pad = runtime.pad(req["pad_model"])
    nets = {name: runtime.context_net(models[name]) for name in SCALES}
    scores = {}
    for index, encoded in frames.items():
        try:
            scores[str(int(index))] = score_frame(m, m._decode_b64_bytes(encoded, "LIVE"), detector, state, pad, nets)
        except ValueError as exc:
            scores[str(index)] = {"error": str(exc)[:40]}
    return {"ok": True, "scores": scores}, 0
