"""MiniFASNet anti-spoof models, which judge the face together with its surroundings."""

import cv2

try:
    import numpy as np
except ImportError:
    np = None  # Same rule as the matcher: only unit tests run without it.

# Crop size around the face that each model was trained with.
SCALES = {"v2": 2.7, "v1se": 4.0}
_INPUT = 80


def valid_models(models):
    return isinstance(models, dict) and set(models) == set(SCALES) and all(
        isinstance(path, str) and path for path in models.values())


def context_crop(image, box, scale):
    """The authors' crop: the face and its surroundings, moved back inside the picture at the edges."""
    height, width = image.shape[:2]
    x, y, w, h = box
    scale = min((height - 1) / h, (width - 1) / w, scale)
    new_w, new_h = w * scale, h * scale
    left = min(max(0.0, x + w / 2 - new_w / 2), max(0.0, width - 1 - new_w))
    top = min(max(0.0, y + h / 2 - new_h / 2), max(0.0, height - 1 - new_h))
    return image[int(top):int(top + new_h) + 1, int(left):int(left + new_w) + 1]


def real_score(net, crop):
    # The models take raw 0-255 BGR values. Class 1 is a real face.
    pixels = cv2.resize(crop, (_INPUT, _INPUT)).astype(np.float32)
    net.setInput(pixels.transpose(2, 0, 1)[None])
    logits = net.forward().reshape(-1)
    if len(logits) != 3 or not np.isfinite(logits).all():
        raise RuntimeError("Invalid context model output")
    odds = np.exp(logits - logits.max())
    return float(odds[1] / odds.sum())


class ContextPad:
    """Both models as one anti-spoof check. The lower score counts, so fooling one is not enough."""

    def __init__(self, nets):
        self.nets = nets

    def crops(self, image, x, y, w, h, width, height):
        return {name: context_crop(image, (x, y, w, h), SCALES[name]) for name in SCALES}

    def score(self, crops, hard_fail_below=0.0):
        lowest = 1.0
        for name in SCALES:
            current = real_score(self.nets[name], crops[name])
            if current < lowest:
                lowest = current
            if hard_fail_below > 0.0 and lowest < hard_fail_below:
                return lowest
        return lowest
