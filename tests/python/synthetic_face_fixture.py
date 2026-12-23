"""Render a fictional, non-biometric face for model integration tests only.

The drawing is deliberately synthetic. It cannot establish recognition accuracy
or represent a live person, and must never be used for enrollment.
"""
import cv2
import numpy as np


def change_look(image, look):
    """Draw a temporary change of appearance over the fictional face."""
    image = image.copy()
    rng = np.random.default_rng(7)
    if "beard" in look:
        mask = np.zeros(image.shape[:2], np.uint8)
        cv2.ellipse(mask, (320, 395), (100, 85), 0, 0, 360, 255, -1)
        cv2.ellipse(mask, (320, 393), (46, 14), 0, 0, 360, 0, -1)
        mask[:372] = 0
        yy, xx = np.mgrid[0:640, 0:640]
        mask[((xx - 320) / 118) ** 2 + ((yy - 305) / 168) ** 2 > 1] = 0
        weight = cv2.GaussianBlur(mask, (9, 9), 0)[..., None] / 255 * .92
        texture = np.clip(np.array([38, 42, 50]) + rng.normal(0, 9, image.shape), 0, 255)
        image = (image * (1 - weight) + texture * weight).astype("uint8")
        cv2.ellipse(image, (320, 368), (42, 8), 0, 0, 360, (36, 40, 48), -1, cv2.LINE_AA)
    if "fringe" in look:
        cv2.fillPoly(image, [np.array([[205, 150], [435, 150], [425, 232], [320, 222], [215, 232]], np.int32)],
                     (30, 34, 40))
    if "long hair" in look:
        for x in (185, 455):
            cv2.rectangle(image, (x - 30, 150), (x + 30, 520), (30, 34, 40), -1)
    if "glasses" in look:
        frame = (25, 25, 28)
        for side in (-1, 1):
            if "glare" in look:
                cv2.ellipse(image, (320 + side * 52, 270), (40, 31), 0, 0, 360, (252, 252, 252), -1, cv2.LINE_AA)
            cv2.ellipse(image, (320 + side * 52, 270), (40, 31), 0, 0, 360, frame, 5, cv2.LINE_AA)
            cv2.line(image, (320 + side * 92, 266), (320 + side * 118, 258), frame, 5, cv2.LINE_AA)
        cv2.line(image, (308, 268), (332, 268), frame, 5, cv2.LINE_AA)
    return image


def render_face():
    height = width = 640
    yy, xx = np.mgrid[0:height, 0:width].astype(np.float32)
    x, y = (xx - 320) / 120, (yy - 305) / 170
    radius = x * x + y * y
    mask = radius < 1
    depth = np.sqrt(np.maximum(0, 1 - radius)) * .75

    def bump(cx, cy, sx, sy, amount):
        return amount * np.exp(-((x - cx) / sx) ** 2 - ((y - cy) / sy) ** 2)

    depth += bump(0, .02, .16, .32, .42) + bump(0, .22, .22, .10, .18)
    for side in (-1, 1):
        depth += bump(side * .45, -.21, .28, .14, -.16)
        depth += bump(side * .43, -.39, .33, .12, .11)
        depth += bump(side * .49, .13, .27, .22, .12)
    depth += bump(0, .57, .37, .12, .11) + bump(0, .79, .34, .14, .10)
    dy, dx = np.gradient(depth)
    nx, ny = -dx * 100, -dy * 100
    light = np.clip((nx * -.25 + ny * -.38 + .89) / np.sqrt(nx * nx + ny * ny + 1), 0, 1)
    rng = np.random.default_rng(42)
    background = np.stack([np.full((height, width), v, dtype=np.float32) for v in (102, 109, 115)], axis=2)
    background += rng.normal(0, 1, (height, width, 1))
    skin = np.array([143, 177, 211], dtype=np.float32) * (.42 + .65 * light)[..., None]
    skin += rng.normal(0, 1.8, (height, width, 1))
    background[mask] = skin[mask]
    image = np.clip(background, 0, 255).astype('uint8')
    hair = (((x / 1.05) ** 2 + ((y + .76) / .50) ** 2) < 1) & (y < -.56 + .12 * x * x)
    image[hair] = np.clip(np.array([34, 38, 45]) + rng.normal(0, 5, (hair.sum(), 1)), 0, 255)

    def ellipse(center, axes, color):
        cv2.ellipse(image, center, axes, 0, 0, 360, color, -1, cv2.LINE_AA)

    for side in (-1, 1):
        cx, cy = 320 + side * 52, 268
        points = np.array([[cx-29, cy], [cx-16, cy-9], [cx, cy-11], [cx+18, cy-7],
                           [cx+29, cy], [cx+16, cy+7], [cx, cy+8], [cx-16, cy+6]], np.int32)
        cv2.fillConvexPoly(image, points, (195, 202, 210), cv2.LINE_AA)
        ellipse((cx, cy), (8, 9), (55, 67, 72))
        ellipse((cx, cy), (4, 6), (22, 27, 30))
        ellipse((cx-2, cy-4), (2, 2), (232, 232, 232))
        cv2.polylines(image, [points[:5]], False, (54, 62, 70), 2, cv2.LINE_AA)
        brow = np.array([[cx-31, cy-23], [cx-18, cy-32], [cx+3, cy-34], [cx+24, cy-28],
                         [cx+31, cy-23], [cx+4, cy-26], [cx-18, cy-25]], np.int32)
        cv2.fillConvexPoly(image, brow, (44, 49, 57), cv2.LINE_AA)
        ellipse((320 + side * 17, 342), (6, 3), (81, 98, 117))
    mouth = np.array([[279, 393], [296, 386], [311, 383], [320, 386], [329, 383],
                      [345, 386], [361, 393], [345, 400], [320, 404], [295, 400]], np.int32)
    cv2.fillPoly(image, [mouth], (100, 109, 155), cv2.LINE_AA)
    cv2.polylines(image, [np.array([[280, 393], [302, 393], [320, 395], [341, 393], [360, 393]], np.int32)],
                  False, (66, 70, 102), 2, cv2.LINE_AA)
    return image
