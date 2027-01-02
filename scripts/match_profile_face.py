#!/usr/bin/env python3
"""Compare server-held face images with OpenCV Zoo YuNet, SFace, and MiniFASNet/MN3."""

import base64
import gc
import json
import math
import os
import signal
import socket
import sys
import time

if __package__:
    from .face_cpu_tuning import cpu_capacity, select_cpu_threads
    from .face_stage_metrics import collect_stages, milliseconds, timed_stage
else:
    from face_cpu_tuning import cpu_capacity, select_cpu_threads
    from face_stage_metrics import collect_stages, milliseconds, timed_stage

try:
    import cv2  # type: ignore  # Installed in the container runtime; script fails closed when absent.
except ImportError:
    print(json.dumps({"match": False, "code": "MATCHER_UNAVAILABLE"}))
    sys.exit(2)

try:
    import numpy as np  # type: ignore
except ImportError:
    np = None  # Allows unit tests stubbing only cv2 to import pure scoring helpers.

# After the OpenCV check above, which must fail closed first.
if __package__:
    from .face_average import distinct_score
    from .face_context_liveness import ContextPad, valid_models
else:
    from face_average import distinct_score
    from face_context_liveness import ContextPad, valid_models

_PAD_MEAN = np.array((151.2405, 119.5950, 107.8395), dtype=np.float32) if np is not None else (151.2405, 119.5950, 107.8395)
_PAD_INV_STD = (
    np.array((1.0 / 63.0105, 1.0 / 56.4570, 1.0 / 55.0035), dtype=np.float32)
    if np is not None
    else None
)
_CLAHE = None
_EMBEDDING_FLOATS = 128
_EMBEDDING_BYTES = _EMBEDDING_FLOATS * 4
_MAX_SOCKET_REQUEST_BYTES = 16 * 1024 * 1024
_VALID_PEER_CHALLENGES = ("blink_twice", "turn_left", "turn_right")

# Canonical normalized oval geometry synchronized 1:1 with resources/js/face-capture-quality.js.
_OVAL_CENTER_X = 0.5
_OVAL_CENTER_Y = 0.5
_OVAL_MAX_WIDTH_FRAC = 0.80
_OVAL_MAX_HEIGHT_FRAC = 0.86
_OVAL_ASPECT = 1.28
# The live guide follows the face. These match guideRange in face-capture-quality.js,
# plus a small allowance because YuNet and the browser detector box faces differently.
_GUIDE_TRAVEL_X = 0.24 + 0.03
_GUIDE_TRAVEL_Y = 0.14 + 0.03


def oval_bounds(width, height):
    """Return canonical normalized (cx, cy, rx, ry) matching the live UI oval 1:1."""
    max_w = float(width) * _OVAL_MAX_WIDTH_FRAC
    max_h = float(height) * _OVAL_MAX_HEIGHT_FRAC
    oval_h = min(max_h, max_w * _OVAL_ASPECT)
    oval_w = oval_h / _OVAL_ASPECT
    return (_OVAL_CENTER_X, _OVAL_CENTER_Y, (oval_w / 2.0) / float(width), (oval_h / 2.0) / float(height))


def guide_center(x, y, w, h, width, height):
    """Centre of the guide that follows this face, limited to the range the live UI allows."""
    ocx, ocy, _, _ = oval_bounds(width, height)
    cx = (float(x) + float(w) / 2.0) / float(width)
    cy = (float(y) + float(h) / 2.0) / float(height)
    return (
        min(ocx + _GUIDE_TRAVEL_X, max(ocx - _GUIDE_TRAVEL_X, cx)),
        min(ocy + _GUIDE_TRAVEL_Y, max(ocy - _GUIDE_TRAVEL_Y, cy)),
    )


def face_in_oval(x, y, w, h, width, height, face=None, tolerance=1.04, center=None):
    """Verify the entire face ellipse (forehead, chin, cheeks) and landmarks fit inside the oval."""
    ocx, ocy, rx, ry = oval_bounds(width, height)
    if center is not None:
        ocx, ocy = center
    fcx = (float(x) + float(w) / 2.0) / float(width)
    fcy = (float(y) + float(h) / 2.0) / float(height)
    frx = (float(w) / 2.0) / float(width)
    fry = (float(h) / 2.0) / float(height)
    for idx in range(16):
        angle = idx * (math.pi / 8.0)
        u = fcx + frx * math.cos(angle)
        v = fcy + fry * math.sin(angle)
        if ((u - ocx) / rx) ** 2 + ((v - ocy) / ry) ** 2 > tolerance:
            return False
    if face is not None:
        for px, py in zip(face[4:14:2], face[5:14:2]):
            u, v = float(px) / float(width), float(py) / float(height)
            if ((u - ocx) / rx) ** 2 + ((v - ocy) / ry) ** 2 > 1.0:
                return False
    return True


def build_result(match, code, similarity=0.0, frame_count=1, frame_consistent=True, liveness_passed=False, extra=None):
    payload = {
        "match": bool(match),
        "code": code,
        "similarity": round(float(similarity), 4),
        "frame_count": int(frame_count),
        "frame_consistent": bool(frame_consistent),
        "liveness_passed": bool(liveness_passed),
    }
    if extra:
        payload.update(extra)
    return payload


def result(match, code, similarity=0.0, frame_count=1, frame_consistent=True, liveness_passed=False):
    print(json.dumps(build_result(match, code, similarity, frame_count, frame_consistent, liveness_passed)))


def _cgroup_cpu_quota():
    """Return effective Linux container CPU quota when readable, else None."""
    try:
        with open("/sys/fs/cgroup/cpu.max", encoding="utf-8") as handle:
            parts = handle.read().strip().split()
            if len(parts) == 2 and parts[0] != "max":
                quota, period = int(parts[0]), int(parts[1])
                if quota > 0 and period > 0:
                    return quota / period
    except OSError:
        pass
    try:
        with open("/sys/fs/cgroup/cpu/cpu.cfs_quota_us", encoding="utf-8") as qh, open(
            "/sys/fs/cgroup/cpu/cpu.cfs_period_us", encoding="utf-8"
        ) as ph:
            quota, period = int(qh.read().strip()), int(ph.read().strip())
            if quota > 0 and period > 0:
                return quota / period
    except OSError:
        pass
    return None


def configure_threads():
    raw = os.environ.get("FACE_MATCH_THREADS", "1").strip().lower()
    if raw == "adaptive":
        threads = cpu_capacity(_cgroup_cpu_quota())
    elif raw == "auto":
        quota = _cgroup_cpu_quota()
        cpus = quota if quota is not None else float(os.cpu_count() or 1)
        threads = 1 if cpus < 2.0 else min(4, max(1, int(cpus)))
    else:
        try:
            threads = max(1, min(8, int(raw)))
        except ValueError:
            threads = 1
    cv2.setNumThreads(threads)
    return threads


def _file_signature(path):
    if not isinstance(path, str) or not path or not os.path.isfile(path):
        raise RuntimeError("Model unavailable")
    st = os.stat(path)
    return (path, st.st_size, st.st_mtime_ns)


class MatcherRuntime:
    """Holds loaded OpenCV models across requests and frees them after idle periods."""

    def __init__(self):
        self._detector = None
        self._detector_sig = None
        self._detector_size_state = [None]
        self._recognizer = None
        self._recognizer_sig = None
        self._pad = None
        self._pad_sig = None
        self._context_nets = {}
        self._last_used = 0.0
        self._cpu_tuning_signature = None

    def touch(self):
        self._last_used = time.monotonic()

    def detector(self, path):
        sig = _file_signature(path)
        if self._detector is None or self._detector_sig != sig:
            self._detector = cv2.FaceDetectorYN.create(
                path, "", (320, 320), score_threshold=0.9, nms_threshold=0.3, top_k=10
            )
            self._detector_sig = sig
            self._detector_size_state = [(320, 320)]
        self.touch()
        return self._detector, self._detector_size_state

    def recognizer(self, path):
        sig = _file_signature(path)
        if self._recognizer is None or self._recognizer_sig != sig:
            self._recognizer = cv2.FaceRecognizerSF.create(path, "")
            self._recognizer_sig = sig
        self.touch()
        return self._recognizer

    def pad(self, path):
        sig = _file_signature(path)
        if self._pad is None or self._pad_sig != sig:
            self._pad = cv2.dnn.readNetFromONNX(path)
            self._pad_sig = sig
        self.touch()
        return self._pad

    def context_net(self, path):
        sig = _file_signature(path)
        if path not in self._context_nets or self._context_nets[path][0] != sig:
            self._context_nets[path] = (sig, cv2.dnn.readNetFromONNX(path))
        self.touch()
        return self._context_nets[path][1]

    def tune_cpu(self, detector_path, recognizer_path, pad_path):
        """Calibrate only synthetic inputs, once per loaded model set."""
        signature = tuple(_file_signature(p) for p in (detector_path, recognizer_path, pad_path))
        if self._cpu_tuning_signature == signature:
            return None
        self._cpu_tuning_signature = signature
        detector, state = self.detector(detector_path)
        recognizer = self.recognizer(recognizer_path)
        pad = self.pad(pad_path)
        previous_size = state[0]
        try:
            rng = np.random.default_rng(73)
            image = rng.integers(0, 256, (640, 640, 3), dtype=np.uint8)
            crop = rng.integers(0, 256, (112, 112, 3), dtype=np.uint8)
            pad_crop = rng.integers(0, 256, (128, 128, 3), dtype=np.uint8)
            _set_detector_input_size(detector, (640, 640), state)

            def run():
                _, faces = detector.detect(image)
                feature = recognizer.feature(normalize_face_lighting(crop)).copy()
                return faces.copy() if faces is not None else None, feature, _score_pad_crop(pad_crop, pad)

            def equal(a, b):
                same_faces = (a[0] is None and b[0] is None) or (
                    a[0] is not None and b[0] is not None and np.array_equal(a[0], b[0])
                )
                return same_faces and np.array_equal(a[1], b[1]) and a[2] == b[2]

            return select_cpu_threads(cv2.setNumThreads, run, equal, cpu_capacity(_cgroup_cpu_quota()))
        except Exception:
            cv2.setNumThreads(1)
            return {"threads": 1, "reason": "calibration_failed"}
        finally:
            if previous_size is not None:
                _set_detector_input_size(detector, previous_size, state)

    def unload(self):
        had_models = any(obj is not None for obj in (self._detector, self._recognizer, self._pad))
        self._detector = None
        self._detector_sig = None
        self._detector_size_state = [None]
        self._recognizer = None
        self._recognizer_sig = None
        self._pad = None
        self._pad_sig = None
        self._context_nets = {}
        self._cpu_tuning_signature = None
        if had_models:
            gc.collect()

    def maybe_unload(self, idle_seconds):
        if idle_seconds > 0 and self._last_used > 0 and (time.monotonic() - self._last_used) >= idle_seconds:
            self.unload()


def _get_clahe():
    global _CLAHE
    if _CLAHE is None:
        _CLAHE = cv2.createCLAHE(clipLimit=1.9, tileGridSize=(4, 4))
    return _CLAHE


def _has_valid_jpeg_eoi(raw_bytes):
    """Reject truncated JPEG streams missing an End-Of-Image marker near the tail."""
    if len(raw_bytes) >= 2 and raw_bytes[:2] == b"\xff\xd8":
        tail = raw_bytes[-min(2048, len(raw_bytes)):]
        return b"\xff\xd9" in tail
    return True


def _decode_image(source, kind):
    raw_bytes = None
    if isinstance(source, (bytes, bytearray, memoryview)):
        raw_bytes = bytes(source)
    elif isinstance(source, str):
        try:
            with open(source, "rb") as handle:
                raw_bytes = handle.read()
        except OSError:
            raw_bytes = None
    if raw_bytes is None or not raw_bytes or not _has_valid_jpeg_eoi(raw_bytes):
        raise ValueError(f"{kind}_IMAGE_UNREADABLE")
    if np is None:
        raise RuntimeError("NumPy unavailable")
    arr = np.frombuffer(raw_bytes, dtype=np.uint8)
    image = cv2.imdecode(arr, cv2.IMREAD_COLOR) if arr.size > 0 else None
    if image is None:
        raise ValueError(f"{kind}_IMAGE_UNREADABLE")
    height, width = image.shape[:2]
    if min(width, height) < 100 or max(width, height) > 2000:
        raise ValueError(f"{kind}_IMAGE_QUALITY")
    return image


def _decode_b64_bytes(encoded, kind):
    if not isinstance(encoded, str) or not encoded:
        raise ValueError(f"{kind}_IMAGE_UNREADABLE")
    try:
        return base64.b64decode(encoded.encode("ascii"), validate=True)
    except Exception as exc:
        raise ValueError(f"{kind}_IMAGE_UNREADABLE") from exc


def _valid_embedding(arr):
    if arr.size != _EMBEDDING_FLOATS or not np.isfinite(arr).all():
        return False
    # SFace consumes float32. Finite elements can still overflow its norm.
    with np.errstate(over="ignore", invalid="ignore"):
        norm = float(np.linalg.norm(arr))
    return math.isfinite(norm) and norm > 0.


def encode_embedding(feature):
    if np is None:
        raise RuntimeError("NumPy unavailable")
    arr = np.asarray(feature, dtype="<f4").reshape(-1)
    if not _valid_embedding(arr):
        raise RuntimeError("Invalid embedding")
    return base64.b64encode(arr.tobytes()).decode("ascii")


def decode_embedding(encoded):
    if np is None or not isinstance(encoded, str) or not encoded or len(encoded) > 1024:
        raise RuntimeError("Invalid cached embedding")
    raw = base64.b64decode(encoded.encode("ascii"), validate=True)
    if len(raw) != _EMBEDDING_BYTES:
        raise RuntimeError("Invalid cached embedding length")
    arr = np.frombuffer(raw, dtype="<f4").astype(np.float32, copy=True).reshape(1, _EMBEDDING_FLOATS)
    if not _valid_embedding(arr):
        raise RuntimeError("Invalid cached embedding values")
    return arr


def encode_thumb(thumb):
    if np is None:
        raise RuntimeError("NumPy unavailable")
    arr = np.clip(np.rint(np.asarray(thumb, dtype=np.float32)), 0, 255).astype(np.uint8).reshape(32, 32)
    return base64.b64encode(arr.tobytes()).decode("ascii")


def decode_thumb(encoded):
    if np is None or not isinstance(encoded, str) or len(encoded) > 2048:
        raise RuntimeError("Invalid cached thumb")
    raw = base64.b64decode(encoded.encode("ascii"), validate=True)
    if len(raw) != 32 * 32:
        raise RuntimeError("Invalid cached thumb length")
    return np.frombuffer(raw, dtype=np.uint8).astype(np.float32).reshape(32, 32)


def _decode_precomputed_sample(item):
    if not isinstance(item, dict):
        raise RuntimeError("Invalid cached sample")
    pose = item.get("pose")
    box = item.get("box")
    pad_score = item.get("pad_score")
    if (
        not isinstance(pose, list) or len(pose) != 2 or not all(isinstance(v, (int, float)) and math.isfinite(float(v)) for v in pose)
        or not isinstance(box, list) or len(box) != 4 or not all(isinstance(v, (int, float)) and math.isfinite(float(v)) for v in box)
        or not isinstance(pad_score, (int, float)) or not math.isfinite(float(pad_score)) or not 0.0 <= float(pad_score) <= 1.0
    ):
        raise RuntimeError("Invalid cached sample geometry")
    feature = decode_embedding(item.get("embedding_b64"))
    thumb = decode_thumb(item.get("thumb_b64"))
    return (float(pose[0]), float(pose[1])), (float(box[0]), float(box[1]), float(box[2]), float(box[3])), float(pad_score), feature, thumb


def _set_detector_input_size(detector, size, size_state=None):
    if size_state is not None:
        if size_state[0] == size:
            return
        detector.setInputSize(size)
        size_state[0] = size
    else:
        detector.setInputSize(size)


def pose_offset(face):
    """A 2D turn proxy from YuNet eye/nose landmarks, not a 3D/PAD estimate.

    Project onto the eye line to avoid treating in-plane head tilt as a turn.
    YuNet landmark indices are documented in FaceDetectorYN::detect().
    """
    dx, dy = float(face[6] - face[4]), float(face[7] - face[5])
    length_squared = dx * dx + dy * dy
    if length_squared < 16 * 16:
        raise ValueError("PROFILE_FACE_TOO_SMALL")
    nx = float(face[8]) - (float(face[4]) + float(face[6])) / 2
    ny = float(face[9]) - (float(face[5]) + float(face[7])) / 2
    offset = (nx * dx + ny * dy) / length_squared
    if not math.isfinite(offset):
        raise ValueError("PROFILE_IMAGE_QUALITY")
    return offset


def validate_pose_offsets(offsets):
    if len(offsets) != 3 or not all(math.isfinite(value) for value in offsets):
        raise ValueError("PROFILE_POSE_VARIATION")
    if abs(offsets[0]) > 0.18:
        raise ValueError("PROFILE_POSE_FRONT")
    turns = [value - offsets[0] for value in offsets[1:]]
    # Opposite turns also work when a device's camera orientation is mirrored.
    if turns[0] * turns[1] >= 0 or min(map(abs, turns)) < 0.12 or max(map(abs, offsets)) > 0.8:
        raise ValueError("PROFILE_POSE_VARIATION")


def _validate_profile_source(source, detector, recognizer, size_state=None, emit_embeddings=False):
    try:
        feature, _ = face_feature(source, detector, recognizer, "PROFILE", size_state=size_state)
        payload = {"valid": True, "code": "PROFILE_READY"}
        if emit_embeddings:
            payload["computed_reference_embeddings"] = [encode_embedding(feature)]
        return payload, 0
    except ValueError as exc:
        return {"valid": False, "code": str(exc)}, 0
    except Exception:
        return {"valid": False, "code": "MATCHER_UNAVAILABLE"}, 2


def validate_profile_image(image_path, detector_path, recognizer_path):
    """Check enrollment-photo quality with the same detector used during matching."""
    if not all(os.path.isfile(path) for path in (image_path, detector_path, recognizer_path)):
        print(json.dumps({"valid": False, "code": "MATCHER_UNAVAILABLE"}))
        return 2
    try:
        configure_threads()
        detector = cv2.FaceDetectorYN.create(
            detector_path, "", (320, 320), score_threshold=0.9, nms_threshold=0.3, top_k=10
        )
        recognizer = cv2.FaceRecognizerSF.create(recognizer_path, "")
        payload, code = _validate_profile_source(image_path, detector, recognizer, [(320, 320)])
        print(json.dumps(payload))
        return code
    except Exception:
        print(json.dumps({"valid": False, "code": "MATCHER_UNAVAILABLE"}))
        return 2


def _validate_view_sources(sources, detector, recognizer, threshold, size_state=None, emit_embeddings=False):
    try:
        if len(sources) != 3 or not math.isfinite(threshold) or not 0 < threshold <= 1:
            raise RuntimeError("Invalid validation parameters")
        captures = [
            face_feature(source, detector, recognizer, "PROFILE", include_pose=True, size_state=size_state)
            for source in sources
        ]
        validate_pose_offsets([capture[2] for capture in captures])
        for index, first in enumerate(captures):
            for second in captures[index + 1:]:
                score = float(recognizer.match(first[0], second[0], cv2.FaceRecognizerSF_FR_COSINE))
                if not math.isfinite(score) or not -1.0001 <= score <= 1.0001:
                    raise RuntimeError("Invalid match result")
                score = max(-1.0, min(1.0, score))
                if score < threshold:
                    raise ValueError("PROFILE_IDENTITY_MISMATCH")
        payload = {"valid": True, "code": "PROFILE_READY"}
        if emit_embeddings:
            payload["computed_reference_embeddings"] = [encode_embedding(capture[0]) for capture in captures]
        return payload, 0
    except ValueError as exc:
        return {"valid": False, "code": str(exc)}, 0
    except Exception:
        return {"valid": False, "code": "MATCHER_UNAVAILABLE"}, 2


def validate_views(paths, detector_path, recognizer_path, threshold_text):
    try:
        threshold = float(threshold_text)
        if not all(os.path.isfile(path) for path in (*paths, detector_path, recognizer_path)):
            raise RuntimeError("Models unavailable")
        configure_threads()
        detector = cv2.FaceDetectorYN.create(
            detector_path, "", (320, 320), score_threshold=0.9, nms_threshold=0.3, top_k=10
        )
        recognizer = cv2.FaceRecognizerSF.create(recognizer_path, "")
        payload, code = _validate_view_sources(paths, detector, recognizer, threshold, [(320, 320)])
        print(json.dumps(payload))
        return code
    except Exception:
        print(json.dumps({"valid": False, "code": "MATCHER_UNAVAILABLE"}))
        return 2


@timed_stage("matching")
def best_reference_score(references, feature, recognizer, frontal=True):
    """Best score against any reference. Frontal faces must also match without what most faces share.

    The lower of the two scores counts, so this can refuse a match but never add one.
    Turned faces have their own lower limit, which was set on the plain score.
    """
    raw_scores = [float(recognizer.match(reference, feature, cv2.FaceRecognizerSF_FR_COSINE)) for reference in references]
    if not raw_scores or not all(math.isfinite(score) and -1.0001 <= score <= 1.0001 for score in raw_scores):
        raise RuntimeError("Invalid reference score")
    if frontal:
        raw_scores = [min(score, distinct_score(reference, feature)) for score, reference in zip(raw_scores, references)]
    return max(-1.0, min(1.0, max(raw_scores)))


def normalize_face_lighting(aligned):
    """Normalize local luminance and extreme ambient color cast anchored on the upper-mid facial skin core.

    Anchoring gamma on the periocular/malar-cheek/nose-bridge region (rows 30..74, cols 22..90,
    25th..90th percentile) makes exposure invariant to newly shaved faces, thick beards, bangs,
    and dark eyeglass rims, while extreme ambient color-cast damping neutralizes harsh warm
    tungsten or cool screen casts without shifting natural skin tones or relaxing match cutoffs.
    """
    lab = cv2.cvtColor(aligned, cv2.COLOR_BGR2LAB)
    lightness = lab[:, :, 0]
    if np is not None and getattr(lightness, "shape", None) == (112, 112):
        a_ch = lab[:, :, 1]
        b_ch = lab[:, :, 2]
        med_a = float(np.median(a_ch[32:74, 24:88]))
        med_b = float(np.median(b_ch[32:74, 24:88]))
        shift_a = (126.0 - med_a) * 0.65 if med_a < 126.0 else ((148.0 - med_a) * 0.65 if med_a > 148.0 else 0.0)
        shift_b = (126.0 - med_b) * 0.65 if med_b < 126.0 else ((156.0 - med_b) * 0.65 if med_b > 156.0 else 0.0)
        if abs(shift_a) >= 1.5:
            lab[:, :, 1] = np.clip(a_ch.astype(np.float32) + shift_a, 0, 255).astype(np.uint8)
        if abs(shift_b) >= 1.5:
            lab[:, :, 2] = np.clip(b_ch.astype(np.float32) + shift_b, 0, 255).astype(np.uint8)

        upper_mid = lightness[30:74, 22:90].astype(np.float32)
        p25, p90 = np.percentile(upper_mid, [25, 90])
        trimmed = upper_mid[(upper_mid >= p25) & (upper_mid <= p90)]
        anchor_mean = float(trimmed.mean()) if trimmed.size >= 32 else float(upper_mid.mean())
        mean_core = max(12.0, min(242.0, anchor_mean))
        gamma = max(0.54, min(1.46, math.log(124.0 / 255.0) / math.log(mean_core / 255.0)))
        if abs(gamma - 1.0) > 0.03:
            lut = np.clip(((np.arange(256, dtype=np.float32) / 255.0) ** gamma) * 255.0, 0, 255).astype(np.uint8)
            lightness = cv2.LUT(lightness, lut)
        clahe_l = _get_clahe().apply(lightness)
        lab[:, :, 0] = cv2.addWeighted(lightness, 0.40, clahe_l, 0.60, 0)
        # Suppress high-ISO CMOS color speckle on noisy budget webcams without affecting clean sensors.
        if float(cv2.Laplacian(lab[:, :, 1], cv2.CV_64F).var()) > 38.0:
            lab[:, :, 1] = cv2.GaussianBlur(lab[:, :, 1], (3, 3), 0.75)
            lab[:, :, 2] = cv2.GaussianBlur(lab[:, :, 2], (3, 3), 0.75)
    else:
        mean_l = float(lightness.mean())
        beta = max(-28.0, min(28.0, (128.0 - mean_l) * 0.35))
        balanced_l = cv2.convertScaleAbs(lightness, alpha=1.0, beta=beta) if abs(beta) >= 4.0 else lightness
        lab[:, :, 0] = _get_clahe().apply(balanced_l)
    return cv2.cvtColor(lab, cv2.COLOR_LAB2BGR)


def _lift_low_light_detection_image(image):
    """Return a non-destructive gamma-lifted copy for YuNet detection in dim scenes."""
    if np is None or image is None:
        return None
    gray_mean = float(cv2.cvtColor(image, cv2.COLOR_BGR2GRAY).mean())
    if gray_mean < 22.0 or gray_mean >= 72.0:
        return None
    gain = min(1.35, 72.0 / gray_mean)
    lut = np.clip(((np.arange(256, dtype=np.float32) / 255.0) ** 0.60) * 255.0 * gain, 0, 255).astype(np.uint8)
    return cv2.LUT(image, lut)


def _shadow_balanced_detection_image(image):
    """Recover backlit or harsh one-sided window shadows strictly for face location (never recognition/PAD)."""
    if np is None or image is None or getattr(image, "ndim", 0) != 3:
        return None
    ih, iw = image.shape[:2]
    if ih < 64 or iw < 64:
        return None
    bgr_f = image.astype(np.float32)
    y_lin = 0.114 * bgr_f[:, :, 0] + 0.587 * bgr_f[:, :, 1] + 0.299 * bgr_f[:, :, 2]
    small_y = cv2.resize(y_lin, (96, 96), interpolation=cv2.INTER_AREA)
    smooth_small = cv2.GaussianBlur(
        np.log(small_y + 12.0), (0, 0), sigmaX=12.0, sigmaY=12.0, borderType=cv2.BORDER_REPLICATE
    )
    smooth_log = cv2.resize(smooth_small, (iw, ih), interpolation=cv2.INTER_LINEAR)
    gain = np.clip(np.exp((math.log(128.0) - smooth_log) * 0.82), 0.45, 3.4)
    balanced = np.clip(bgr_f * gain[..., None], 0, 255).astype(np.uint8)
    lab = cv2.cvtColor(balanced, cv2.COLOR_BGR2LAB)
    l_ch, a_ch, b_ch = cv2.split(lab)
    l_eq = cv2.createCLAHE(clipLimit=2.0, tileGridSize=(6, 6)).apply(l_ch)
    return cv2.cvtColor(cv2.merge((l_eq, a_ch, b_ch)), cv2.COLOR_LAB2BGR)


def _inner_face_tone_stats(gray):
    """Measure luminance and contrast anchored on facial skin so dark hair, bangs, or beards don't skew lighting."""
    gh, gw = gray.shape[:2]
    if gh >= 24 and gw >= 24:
        y0 = int(gh * 0.18)
        y1 = max(y0 + 1, int(gh * 0.88))
        x0 = int(gw * 0.14)
        x1 = max(x0 + 1, int(gw * 0.86))
        core = gray[y0:y1, x0:x1]
        uy0 = int(gh * 0.22)
        uy1 = max(uy0 + 1, int(gh * 0.64))
        ux0 = int(gw * 0.16)
        ux1 = max(ux0 + 1, int(gw * 0.84))
        upper_core = gray[uy0:uy1, ux0:ux1]
        full_m, full_s = cv2.meanStdDev(gray)
        core_m, core_s = cv2.meanStdDev(core)
        up_m, up_s = cv2.meanStdDev(upper_core)
        full_mean = float(full_m[0, 0])
        eff_mean = max(full_mean, float(core_m[0, 0]), float(up_m[0, 0]))
        eff_contrast = max(float(full_s[0, 0]), float(core_s[0, 0]), float(up_s[0, 0]))
        return full_mean, eff_mean, eff_contrast
    full_mean = float(gray.mean())
    eff_std = float(gray.std())
    return full_mean, full_mean, eff_std


def _detect_at_scale(image, detector, det_scale, width, height, size_state, denoise=False):
    if abs(det_scale - 1.0) > 1e-6:
        det_w = max(100, int(round(width * det_scale)))
        det_h = max(100, int(round(height * det_scale)))
        interp = cv2.INTER_AREA if det_scale < 1.0 else cv2.INTER_LINEAR
        det_image = cv2.resize(image, (det_w, det_h), interpolation=interp)
    else:
        det_w, det_h = width, height
        det_image = image
    if denoise:
        det_image = cv2.GaussianBlur(det_image, (5, 5), 1.2)
    _set_detector_input_size(detector, (det_w, det_h), size_state)
    _, faces = detector.detect(det_image)
    return faces


def _unscale_face(face, det_scale):
    if abs(det_scale - 1.0) > 1e-6:
        if hasattr(face, "copy"):
            face = face.copy()
            face[:14] = face[:14] / det_scale
        else:
            face = [float(v) / det_scale if i < 14 else v for i, v in enumerate(face)]
    return face


@timed_stage("detection")
def detect_primary_face(image, detector, kind, size_state=None, fast_max_side=None, require_precise_landmarks=False):
    """Detect a single face using optional two-stage fast->full YuNet detection."""
    height, width = image.shape[:2]
    max_side = max(width, height)

    # A high face-detection score does not guarantee that eye and mouth landmarks
    # are precise enough for small liveness movements. Use the full frame whenever
    # the caller relies on those landmarks to verify a challenge.
    if kind == "LIVE" and fast_max_side and max_side > fast_max_side and not require_precise_landmarks:
        fast_scale = float(fast_max_side) / max_side
        fast_faces = _detect_at_scale(image, detector, fast_scale, width, height, size_state)
        if fast_faces is not None and len(fast_faces) > 1:
            raise ValueError(f"{kind}_MULTIPLE_FACES")
        if fast_faces is not None and len(fast_faces) == 1:
            candidate = fast_faces[0]
            if len(candidate) == 15 and np.isfinite(candidate).all() and .92 <= float(candidate[14]) <= 1.:
                return _unscale_face(candidate, fast_scale), width, height

    if max_side > 640:
        det_scale = 640.0 / max_side
    elif max_side < 220:
        det_scale = min(1.8, 240.0 / max_side)
    else:
        det_scale = 1.0

    faces = _detect_at_scale(image, detector, det_scale, width, height, size_state)
    if faces is None or len(faces) == 0:
        lifted = _lift_low_light_detection_image(image)
        if lifted is not None:
            faces = _detect_at_scale(lifted, detector, det_scale, width, height, size_state)
    if faces is None or len(faces) == 0:
        # Heavy grain from weak sensors hides faces from YuNet. Locate the face on a
        # smoothed copy only: quality, anti-spoof and matching keep the original pixels.
        faces = _detect_at_scale(image, detector, det_scale, width, height, size_state, denoise=True)
    if (faces is None or len(faces) == 0) and np is not None and hasattr(detector, "setScoreThreshold"):
        # Backlit windows, harsh one-sided shadows, tilted phones, and close-up selfie framing
        # drop YuNet's 640px score below 0.90. Retry on a shadow-balanced copy and YuNet's
        # stride-aligned scales while keeping 0.70 bystander vetoes and original pixels intact.
        shadow_balanced = _shadow_balanced_detection_image(image)
        fallback_scales = [det_scale]
        for target_side in (480.0, 352.0):
            if max_side > target_side + 24.0:
                sc = target_side / max_side
                if all(abs(sc - prev) > 0.04 for prev in fallback_scales):
                    fallback_scales.append(sc)
        detector.setScoreThreshold(0.70)
        try:
            sources = [s for s in (shadow_balanced, image) if s is not None]
            found_scale = det_scale
            for sc in fallback_scales:
                for src in sources:
                    cand_faces = _detect_at_scale(src, detector, sc, width, height, size_state)
                    if cand_faces is not None and len(cand_faces) > 1:
                        raise ValueError(f"{kind}_MULTIPLE_FACES")
                    if (cand_faces is not None and len(cand_faces) == 1
                            and len(cand_faces[0]) == 15 and np.isfinite(cand_faces[0]).all()
                            and 0.74 <= float(cand_faces[0][14]) <= 1.0):
                        faces = cand_faces
                        found_scale = sc
                        break
                if faces is not None and len(faces) == 1:
                    det_scale = found_scale
                    break
        finally:
            detector.setScoreThreshold(0.90)
    if faces is None or len(faces) == 0:
        raise ValueError(f"{kind}_FACE_NOT_FOUND")
    if len(faces) != 1:
        raise ValueError(f"{kind}_MULTIPLE_FACES")

    if len(faces[0]) != 15 or not np.isfinite(faces[0]).all() or not .74 <= float(faces[0][14]) <= 1.:
        raise ValueError(f"{kind}_FACE_NOT_FOUND")
    face = _unscale_face(faces[0], det_scale)
    return face, width, height


def scale_invariant_blur_variance(gray_crop, eff_mean=None):
    """Measure focus variance at a bounded canonical face scale with low-light contrast compensation."""
    ch, cw = gray_crop.shape[:2]
    max_dim = max(cw, ch)
    if max_dim > 220:
        scale = 160.0 / max_dim
        sample = cv2.resize(
            gray_crop,
            (max(40, int(round(cw * scale))), max(40, int(round(ch * scale)))),
            interpolation=cv2.INTER_AREA,
        )
    else:
        sample = gray_crop
    raw_var = float(cv2.Laplacian(sample, cv2.CV_64F).var())
    if np is not None:
        if eff_mean is None:
            _, eff_mean, _ = _inner_face_tone_stats(sample)
        if 28.0 <= eff_mean < 92.0:
            den_sample_var = float(cv2.Laplacian(cv2.GaussianBlur(sample, (3, 3), 0.8), cv2.CV_64F).var())
            if den_sample_var >= 5.0:
                return raw_var * min(2.6, (92.0 / eff_mean) ** 1.35)
    return raw_var


def denoised_aligned_blur_variance(aligned_gray):
    """Measure aligned facial detail after suppressing single-pixel noise/JPEG ringing."""
    smoothed = cv2.GaussianBlur(aligned_gray, (5, 5), 1.10)
    return float(cv2.Laplacian(smoothed, cv2.CV_64F).var())


def _validate_aligned_crop(aligned, kind, native_face_dim=None):
    """Enforce consistent focus (noise-resistant, low-light & low-res compensated) and landmark visibility."""
    aligned_gray = cv2.cvtColor(aligned, cv2.COLOR_BGR2GRAY)
    if aligned_gray.shape != (112, 112):
        raise RuntimeError("Incompatible SFace alignment")
    raw_focus = float(cv2.Laplacian(aligned_gray, cv2.CV_64F).var())
    den_focus = denoised_aligned_blur_variance(aligned_gray)
    core_mean = float(aligned_gray[24:102, 18:94].mean()) if np is not None else float(aligned_gray.mean())
    gain_comp = min(2.8, (92.0 / core_mean) ** 1.45) if 28.0 <= core_mean < 92.0 else 1.0
    upsample_comp = (
        min(2.0, (112.0 / float(native_face_dim)) ** 1.35)
        if native_face_dim is not None and 48.0 <= float(native_face_dim) < 112.0
        else 1.0
    )
    total_comp = min(3.2, gain_comp * upsample_comp)
    eff_den_focus = den_focus * total_comp
    eff_raw_focus = raw_focus * total_comp if den_focus >= 3.5 else raw_focus
    if eff_raw_focus < 18.0 or eff_den_focus < 15.0:
        raise ValueError(f"{kind}_IMAGE_BLURRY")
    # Look for completely featureless or clipped landmark regions. Never
    # classify glasses or skin colour. These regions are not recognition crops.
    min_std = 2.8 if core_mean < 65.0 else 4.0
    dark_floor = 3 if core_mean < 65.0 else 5
    for region in (aligned_gray[46:57, 28:49], aligned_gray[46:57, 63:84], aligned_gray[85:97, 34:78]):
        if region.std() < min_std or np.mean((region < dark_floor) | (region > 250)) > .85:
            # A fully white lens also hides the eye. Give the reason the user can act on.
            glare = _has_specular_eye_glare(aligned_gray)[0]
            raise ValueError(f"{kind}_FACE_GLARE" if glare else f"{kind}_FACE_OBSTRUCTED")
    return aligned_gray, eff_raw_focus


def _check_landmark_geometry(face, x, y, w, h, kind):
    """Validate all 5 YuNet landmarks lie inside the face box with valid eye/mouth geometry."""
    if not all(x <= float(px) <= x + w and y <= float(py) <= y + h
               for px, py in zip(face[4:14:2], face[5:14:2])):
        raise ValueError(f"{kind}_FACE_OBSTRUCTED")
    left, right = sorted([(float(face[4]), float(face[5])), (float(face[6]), float(face[7]))])
    dx, dy = right[0] - left[0], right[1] - left[1]
    eye_length = math.hypot(dx, dy)
    # alignCrop() removes in-plane head/phone tilt via its 5-point similarity transform;
    # allow natural handheld tilt up to ~24.8 deg while rejecting extreme sideways rolls.
    if eye_length < 16 or abs(dy / eye_length) > 0.42:
        raise ValueError("LIVE_POSE_MISMATCH" if kind == "LIVE" else f"{kind}_IMAGE_QUALITY")
    ex, ey = (left[0] + right[0]) / 2, (left[1] + right[1]) / 2
    nx, ny = float(face[8]) - ex, float(face[9]) - ey
    mx, my = (float(face[10]) + float(face[12])) / 2 - ex, (float(face[11]) + float(face[13])) / 2 - ey
    mouth_height = (my * dx - mx * dy) / eye_length
    if mouth_height < 12:
        raise ValueError("LIVE_POSE_MISMATCH" if kind == "LIVE" else f"{kind}_IMAGE_QUALITY")
    return ((nx * dx + ny * dy) / eye_length ** 2, (ny * dx - nx * dy) / eye_length / mouth_height)


@timed_stage("quality")
def face_feature(image_source, detector, recognizer, kind, include_pose=False, size_state=None):
    image = _decode_image(image_source, kind)
    face, width, height = detect_primary_face(image, detector, kind, size_state=size_state)
    x, y, w, h = map(float, face[:4])
    min_w_ratio, min_h_ratio = (0.23, 0.27) if kind == "LIVE" else (0.16, 0.18)
    min_face_px = 52 if min(width, height) < 480 else 65
    if min(w, h) < min_face_px or w < width * min_w_ratio or h < height * min_h_ratio:
        raise ValueError(f"{kind}_FACE_TOO_SMALL")
    if x < 0 or y < 0 or x + w > width or y + h > height:
        raise ValueError(f"{kind}_FACE_POSITION")

    x0, y0 = max(0, int(x)), max(0, int(y))
    x1, y1 = min(width, math.ceil(x + w)), min(height, math.ceil(y + h))
    if x1 - x0 >= 32 and y1 - y0 >= 32:
        native_gray = cv2.cvtColor(image[y0:y1, x0:x1], cv2.COLOR_BGR2GRAY)
        full_mean, eff_mean, eff_contrast = _inner_face_tone_stats(native_gray)
        min_mean = 32.0 if kind == "LIVE" else 34.0
        if eff_mean < min_mean or full_mean > 228.0 or eff_contrast < 10.0:
            raise ValueError("LIVE_IMAGE_LIGHTING" if kind == "LIVE" else f"{kind}_IMAGE_QUALITY")
        if scale_invariant_blur_variance(native_gray, eff_mean=eff_mean) < 20.0:
            raise ValueError(f"{kind}_IMAGE_BLURRY")

    _check_landmark_geometry(face, x, y, w, h, kind)

    aligned = recognizer.alignCrop(image, face)
    _validate_aligned_crop(aligned, kind, native_face_dim=min(w, h))

    # Apply identical luminance normalization to enrollment and live crops. This
    # helps SFace compare faces captured under different indoor lighting while
    # keeping the configured similarity threshold and multi-frame rule intact.
    feature = _checked_feature(recognizer, aligned)
    box = (
        float(face[0] + face[2] / 2) / width,
        float(face[1] + face[3] / 2) / height,
        float(face[2]) / width,
        float(face[3]) / height,
    )

    return (feature, box, pose_offset(face)) if include_pose else (feature, box)


# PAD alignments: (vertical offset as a fraction of the YuNet box height, scale).
# anti-spoof-mn3 is stable on the detector's own face box. Moving the crop up to the
# forehead put a genuine, sharp, well-lit phone capture on a steep edge of the model:
# neighbouring crops of one frame scored 0.56 and 0.99. The low scores once blamed on
# this framing came from dim frames, which _normalize_pad_exposure() now corrects.
_PAD_ALIGNMENTS = ((0.0, 1.0), (0.0, 1.05), (-0.03, 1.08))


def _normalize_pad_exposure(region):
    """Calibrate under-exposed PAD crops toward MN3's nominal skin luminance without passing spoofs."""
    if np is None or region is None or getattr(region, "ndim", 0) != 3:
        return region
    rh, rw = region.shape[:2]
    if rh < 16 or rw < 16:
        return region
    core = region[int(rh * 0.28):int(rh * 0.86), int(rw * 0.20):int(rw * 0.80)]
    core_gray = cv2.cvtColor(core if core.size else region, cv2.COLOR_BGR2GRAY)
    mean_core = float(np.mean(core_gray))
    if mean_core >= 118.0 or mean_core < 18.0:
        return region
    gain = min(2.10, 123.0 / mean_core)
    scaled = region.astype(np.float32) * gain
    hi = scaled > 215.0
    if np.any(hi):
        scaled[hi] = 215.0 + 40.0 * np.tanh((scaled[hi] - 215.0) / 40.0)
    return np.clip(scaled, 0, 255).astype(np.uint8)


def _pad_crops(image, x, y, w, h, width, height):
    """Return a (N, 128, 128, 3) stack of face-box crops robust across HD, VGA, SD, and MJPEG cameras."""
    crops = []
    for dy, scale in _PAD_ALIGNMENTS:
        cw = min(width, max(32, int(round(w * scale))))
        ch = min(height, max(32, int(round(h * scale))))
        cx, cy = x + w / 2.0, y + h / 2.0 + dy * h
        x0 = max(0, min(width - cw, int(round(cx - cw / 2.0))))
        y0 = max(0, min(height - ch, int(round(cy - ch / 2.0))))
        region = _normalize_pad_exposure(image[y0:y0 + ch, x0:x0 + cw])
        max_dim = max(cw, ch)
        if np is not None and getattr(region, "ndim", 0) == 3:
            # Deblock 4:2:0 JPEG/MJPEG chroma macroblocks on Cr/Cb without dulling Y skin micro-texture.
            ycrcb = cv2.cvtColor(region, cv2.COLOR_BGR2YCrCb)
            y_ch, cr_ch, cb_ch = cv2.split(ycrcb)
            cr_ch = cv2.GaussianBlur(cr_ch, (3, 3), 0.75)
            cb_ch = cv2.GaussianBlur(cb_ch, (3, 3), 0.75)
            if max_dim > 260:
                y_ch = cv2.GaussianBlur(y_ch, (3, 3), 0.50)
            region = cv2.cvtColor(cv2.merge((y_ch, cr_ch, cb_ch)), cv2.COLOR_YCrCb2BGR)
        elif max_dim > 260:
            region = cv2.GaussianBlur(region, (3, 3), 0.50)
        interp = cv2.INTER_AREA if max_dim > 128 else cv2.INTER_CUBIC
        crops.append(cv2.resize(region, (128, 128), interpolation=interp))
    return np.stack(crops)


@timed_stage("liveness")
def _score_pad_crop(pad_crop_128, pad):
    """Score one crop, or the median of a crop stack with fast early consensus when unambiguous."""
    if np is not None and getattr(pad_crop_128, "ndim", 3) == 4:
        if len(pad_crop_128) == 3:
            s0 = _score_single_pad_crop(pad_crop_128[0], pad)
            s1 = _score_single_pad_crop(pad_crop_128[1], pad)
            if abs(s0 - s1) <= 0.02 and (min(s0, s1) >= 0.96 or max(s0, s1) <= 0.12):
                return (s0 + s1) * 0.5
            s2 = _score_single_pad_crop(pad_crop_128[2], pad)
            return sorted((s0, s1, s2))[1]
        scores = sorted(_score_single_pad_crop(crop, pad) for crop in pad_crop_128)
        return scores[len(scores) // 2]
    return _score_single_pad_crop(pad_crop_128, pad)


def _score_single_pad_crop(pad_crop_128, pad):
    # Raw RGB face crop, normalized exactly as specified by the ONNX model.
    if np is not None:
        rgb = cv2.cvtColor(pad_crop_128, cv2.COLOR_BGR2RGB).astype(np.float32)
        rgb -= _PAD_MEAN
        rgb *= _PAD_INV_STD
        pad.setInput(rgb.transpose(2, 0, 1)[None])
    else:
        rgb = cv2.cvtColor(pad_crop_128, cv2.COLOR_BGR2RGB).astype("float32")
        rgb = (rgb - (151.2405, 119.5950, 107.8395)) / (63.0105, 56.4570, 55.0035)
        pad.setInput(rgb.transpose(2, 0, 1)[None].astype("float32"))
    scores = pad.forward().reshape(-1)
    if len(scores) != 2 or not all(math.isfinite(float(score)) and 0 <= score <= 1 for score in scores):
        raise RuntimeError("Invalid PAD output")
    if abs(float(scores.sum()) - 1) > 0.02:
        raise RuntimeError("Invalid PAD probabilities")
    return float(scores[0])


@timed_stage("quality")
def inspect_attendance_frame(source, detector, recognizer, size_state=None, fast_max_side=None, return_native_dim=False, make_pad_crops=None, include_thumb=True):
    """Phase 1: detect, validate quality & pose, and return compact PAD/aligned crops."""
    image = _decode_image(source, "LIVE")
    face, width, height = detect_primary_face(
        image,
        detector,
        "LIVE",
        size_state=size_state,
        fast_max_side=fast_max_side,
        require_precise_landmarks=True,
    )
    x, y, w, h = map(float, face[:4])
    ocx, ocy, rx, ry = oval_bounds(width, height)
    oval_w, oval_h = rx * 2.0 * width, ry * 2.0 * height
    min_face_px = 52 if min(width, height) < 480 else 65
    if w > oval_w * 0.98 or h > oval_h * 0.98 or w > width * 0.84 or h > height * 0.89:
        raise ValueError("LIVE_FACE_TOO_CLOSE")
    if min(w, h) < min_face_px or w < oval_w * 0.31 or h < oval_h * 0.31:
        raise ValueError("LIVE_FACE_TOO_SMALL")
    if x < 0 or y < 0 or x + w > width or y + h > height:
        raise ValueError("LIVE_FACE_POSITION")
    box = ((x + w / 2) / width, (y + h / 2) / height, w / width, h / height)
    centered = (face_in_oval(x, y, w, h, width, height, face)
                and abs(box[0] - ocx) <= rx * 0.38 and abs(box[1] - ocy) <= ry * 0.40)
    if not centered:
        # Away from the middle, the guide must be able to reach the face and the
        # anti-spoof crop, which starts above the brows, must be complete.
        gcx, gcy = guide_center(x, y, w, h, width, height)
        if (not face_in_oval(x, y, w, h, width, height, face, center=(gcx, gcy))
                or abs(box[0] - gcx) > rx * 0.38 or abs(box[1] - gcy) > ry * 0.40
                or y - 0.14 * h < 0):
            raise ValueError("LIVE_FACE_POSITION")

    crop = image[int(y):math.ceil(y + h), int(x):math.ceil(x + w)]
    gray = cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY)
    full_mean, eff_mean, eff_contrast = _inner_face_tone_stats(gray)
    if eff_mean < 32.0 or full_mean > 228.0 or eff_contrast < 10.0:
        raise ValueError("LIVE_IMAGE_LIGHTING")
    if scale_invariant_blur_variance(gray, eff_mean=eff_mean) < 20.0:
        raise ValueError("LIVE_IMAGE_BLURRY")

    pose = _check_landmark_geometry(face, x, y, w, h, "LIVE")

    pad_crop = (make_pad_crops or _pad_crops)(image, x, y, w, h, width, height)
    aligned = recognizer.alignCrop(image, face)
    thumb = cv2.resize(gray, (32, 32)).astype("float32") if include_thumb else None
    if return_native_dim:
        return pose, box, pad_crop, aligned, thumb, min(w, h)
    return pose, box, pad_crop, aligned, thumb


def attendance_sample(path, detector, recognizer, pad):
    pose, box, pad_crop, aligned, thumb = inspect_attendance_frame(path, detector, recognizer)
    pad_score = _score_pad_crop(pad_crop, pad)
    feature = _face_embedding(recognizer, aligned)
    if hasattr(feature, "copy"):
        feature = feature.copy()
    return pose, box, pad_score, feature, thumb


def expected_attendance_poses(poses):
    expected = ["front", "front"]
    for pose in poses[1:]:
        expected.extend(["front", pose, pose])
    return expected


@timed_stage("liveness")
def check_attendance_motion_step(index, pose, box, pixels, expected, front_yaw, front_pitch, prev):
    yaw, pitch = pose
    if index == 0:
        return abs(yaw) <= 0.14 and 0.32 <= pitch <= 0.76
    turn, tilt = yaw - front_yaw, pitch - front_pitch
    role = expected[index]
    if role == "front":
        ok = abs(turn) <= 0.10 and abs(tilt) <= 0.075
    elif role == "left":
        ok = 0.13 <= turn <= 0.65 and abs(tilt) <= 0.16
    elif role == "right":
        ok = -0.65 <= turn <= -0.13 and abs(tilt) <= 0.16
    elif role == "up":
        ok = -0.36 <= tilt <= -0.095 and abs(turn) <= 0.19
    elif role == "down":
        ok = 0.095 <= tilt <= 0.36 and abs(turn) <= 0.19
    else:
        ok = False
    if not ok:
        return False

    prev_pose, prev_box, prev_pixels = prev
    if math.hypot(box[0] - prev_box[0], box[1] - prev_box[1]) > 0.20:
        return False
    if max(abs(box[i] - prev_box[i]) for i in (2, 3)) > 0.21:
        return False
    # Duplicate images sometimes differ only in metadata or compression.
    if float(abs(pixels - prev_pixels).mean()) < 0.30:
        return False
    if expected[index] == expected[index - 1] and (
        abs(yaw - prev_pose[0]) > 0.09 or abs(pitch - prev_pose[1]) > 0.075
    ):
        return False
    return True


def attendance_motion(samples, poses):
    """Check ordered movements and stable holds using server-detected landmarks."""
    front_yaw, front_pitch = samples[0][0]
    expected = expected_attendance_poses(poses)
    for index, (pose, box, _, _, pixels) in enumerate(samples):
        prev = None if index == 0 else (samples[index - 1][0], samples[index - 1][1], samples[index - 1][4])
        if not check_attendance_motion_step(index, pose, box, pixels, expected, front_yaw, front_pitch, prev):
            return False
    return True


def _check_pad_fail_fast(pad_crops, pad, pad_threshold):
    """Run anti-spoofing before SFace. Stop immediately on any score < 0.5."""
    weakest = 1.0
    for pad_crop in pad_crops:
        score = _score_pad_crop(pad_crop, pad)
        if score < weakest:
            weakest = score
        if score < 0.5:
            return False, "LIVENESS_FAILED"
    if weakest < pad_threshold:
        return False, "LIVENESS_UNCERTAIN"
    return True, None


def _score_attendance_features(features, poses, references, recognizer, threshold):
    count = len(features)
    expected = expected_attendance_poses(poses)
    ref_scores = [best_reference_score(references, feature, recognizer) for feature in features]

    front_scores = [ref_scores[index] for index, role in enumerate(expected) if role == "front"]
    front_anchors = [
        best_reference_score([features[0]], features[index], recognizer)
        for index, role in enumerate(expected)
        if index > 0 and role == "front"
    ]
    side_scores = [ref_scores[index] for index, role in enumerate(expected) if role in ("left", "right")]

    # Adjacent checks: held same-pose frames (e.g. front->front or left->left) must match strictly,
    # while cross-pose transitions (front<->side/pitch) avoid penalizing natural head turns when
    # enrolled references and front anchors already confirm identity.
    raw_adjacent = []
    adjacent_scores = []
    cross_pose_margin = 0.04
    for index in range(1, count):
        adj_s = best_reference_score([features[index - 1]], features[index], recognizer)
        raw_adjacent.append(adj_s)
        same_pose = expected[index] == expected[index - 1]
        adjacent_scores.append(adj_s if same_pose else min(1.0, adj_s + cross_pose_margin))

    # Enrollment captures front/left/right views but not up/down pitches; combine enrolled
    # similarity with continuous adjacent-frame transition while keeping a hard floor.
    pitch_floor = max(0.0, threshold - 0.05)
    pitch_scores = []
    for index, role in enumerate(expected):
        if role not in ("up", "down"):
            continue
        ref_s = ref_scores[index]
        adj_s = raw_adjacent[index - 1]
        if ref_s < pitch_floor:
            pitch_scores.append(ref_s)
        else:
            pitch_scores.append(min(adj_s, 0.55 * ref_s + 0.45 * adj_s))

    score = min([*front_scores, *front_anchors, *side_scores, *adjacent_scores, *pitch_scores])
    # Leave a small rejection band above the ordinary matching threshold.
    matched = score >= min(1.0, threshold + 0.025)
    code = "MATCH" if matched else ("IDENTITY_UNCERTAIN" if score >= threshold else "BIOMETRIC_MISMATCH")
    return build_result(matched, code, score, count, liveness_passed=True)


def verify_attendance(samples, poses, references, recognizer, threshold, pad_threshold):
    count = len(samples)
    if not attendance_motion(samples, poses):
        result(False, "LIVE_POSE_MISMATCH", frame_count=count, frame_consistent=False)
        return
    weakest_pad = min(sample[2] for sample in samples)
    if weakest_pad < pad_threshold:
        code = "LIVENESS_FAILED" if weakest_pad < 0.5 else "LIVENESS_UNCERTAIN"
        result(False, code, frame_count=count)
        return
    features = [sample[3] for sample in samples]
    print(json.dumps(_score_attendance_features(features, poses, references, recognizer, threshold)))


def _evaluate_peer_snap(samples, challenge, references, recognizer, threshold, pad_threshold):
    count = len(samples)
    if count != 5:
        return build_result(False, "INCOMPLETE_MULTI_FRAME_CAPTURE", frame_count=count, frame_consistent=False)

    weakest_pad = min(sample[2] for sample in samples)
    if weakest_pad < pad_threshold:
        code = "LIVENESS_FAILED" if weakest_pad < 0.5 else "LIVENESS_UNCERTAIN"
        return build_result(False, code, frame_count=count)

    yaws = []
    boxes = []
    pixels = []
    features = []
    max_pixel_diff = 0.0
    for index, ((yaw, _pitch), box, _pad_score, feature, gray_thumb) in enumerate(samples):
        yaws.append(yaw)
        boxes.append(box)
        pixels.append(gray_thumb)
        features.append(feature)
        if index > 0:
            prev_box = boxes[index - 1]
            if math.hypot(box[0] - prev_box[0], box[1] - prev_box[1]) > 0.28:
                return build_result(False, "LIVE_FRAME_INCONSISTENT", frame_count=count, frame_consistent=False)
            if max(abs(box[i] - prev_box[i]) for i in (2, 3)) > 0.28:
                return build_result(False, "LIVE_FRAME_INCONSISTENT", frame_count=count, frame_consistent=False)
            diff = float(abs(gray_thumb - pixels[index - 1]).mean())
            if diff > max_pixel_diff:
                max_pixel_diff = diff

    # Require non-identical dynamic motion across the 5 frames (blocks static photo replay).
    if max_pixel_diff < 0.20:
        return build_result(False, "LIVENESS_FAILED", frame_count=count, frame_consistent=False)

    yaw_deltas = [y - yaws[0] for y in yaws]
    yaw_span = max(yaws) - min(yaws)
    if challenge == "turn_left" and max(yaw_deltas) < 0.08 and yaw_span < 0.10:
        return build_result(False, "LIVE_POSE_MISMATCH", frame_count=count, frame_consistent=False)
    if challenge == "turn_right" and min(yaw_deltas) > -0.08 and yaw_span < 0.10:
        return build_result(False, "LIVE_POSE_MISMATCH", frame_count=count, frame_consistent=False)

    adjacent_scores = [
        best_reference_score([features[i - 1]], features[i], recognizer)
        for i in range(1, count)
    ]
    if min(adjacent_scores) < max(0.24, threshold - 0.08):
        return build_result(False, "LIVE_FRAME_INCONSISTENT", min(adjacent_scores), count, frame_consistent=False)

    ref_scores = [best_reference_score(references, feature, recognizer) for feature in features]
    similarity = min(ref_scores)
    matched = similarity >= threshold
    code = "MATCH" if matched else "BIOMETRIC_MISMATCH"
    return build_result(matched, code, similarity, count, frame_consistent=True, liveness_passed=True)


def verify_peer_snap(samples, challenge, references, recognizer, threshold, pad_threshold):
    print(json.dumps(_evaluate_peer_snap(samples, challenge, references, recognizer, threshold, pad_threshold)))


def _resolve_references(ref_embeddings_b64, ref_sources, detector, recognizer, size_state, emit_embeddings):
    if ref_embeddings_b64 is not None:
        if not isinstance(ref_embeddings_b64, list) or not 1 <= len(ref_embeddings_b64) <= 3:
            raise RuntimeError("Invalid reference embeddings")
        return [decode_embedding(item) for item in ref_embeddings_b64], None
    if not isinstance(ref_sources, list) or not 1 <= len(ref_sources) <= 3:
        raise RuntimeError("Invalid reference set")
    references = [face_feature(src, detector, recognizer, "PROFILE", size_state=size_state)[0] for src in ref_sources]
    emitted = [encode_embedding(feat) for feat in references] if emit_embeddings else None
    return references, emitted


def _fast_side_for_attendance(index):
    # Use 480px on frames 0 and 7 for extra guard against smaller background faces,
    # and YuNet's native 320px window on intermediate frames (auto-fallback to 640px).
    return 480 if index in (0, 7) else 320


def _run_extract_samples(frames_by_index, poses, pad_model, pad_threshold, runtime, detector_path, recognizer_path, front_pose=None, prev_samples=None):
    detector, size_state = runtime.detector(detector_path)
    recognizer = runtime.recognizer(recognizer_path)
    pad = runtime.pad(pad_model) if pad_model else None
    expected = expected_attendance_poses(poses) if poses else None
    prev_map = prev_samples if isinstance(prev_samples, dict) else {}

    front_yaw = float(front_pose[0]) if isinstance(front_pose, list) and len(front_pose) == 2 else None
    front_pitch = float(front_pose[1]) if isinstance(front_pose, list) and len(front_pose) == 2 else None

    extracted = {}
    local_prev = {}
    for index in sorted(frames_by_index.keys()):
        source = frames_by_index[index]
        pose, box, pad_crop, aligned, thumb = inspect_attendance_frame(
            source, detector, recognizer, size_state=size_state, fast_max_side=_fast_side_for_attendance(index)
        )
        if index == 0:
            front_yaw, front_pitch = pose
        if expected is not None and front_yaw is not None and front_pitch is not None:
            prev_entry = None
            if index > 0:
                if (index - 1) in local_prev:
                    prev_entry = local_prev[index - 1]
                elif str(index - 1) in prev_map:
                    pm = prev_map[str(index - 1)]
                    prev_entry = (
                        (float(pm["pose"][0]), float(pm["pose"][1])),
                        (float(pm["box"][0]), float(pm["box"][1]), float(pm["box"][2]), float(pm["box"][3])),
                        decode_thumb(pm["thumb_b64"]),
                    )
            if index == 0 or prev_entry is not None:
                if not check_attendance_motion_step(index, pose, box, thumb, expected, front_yaw, front_pitch, prev_entry):
                    return {"ok": False, "code": "LIVE_POSE_MISMATCH"}, 0

        pad_score = 1.0
        if pad is not None:
            pad_score = _score_pad_crop(pad_crop, pad)
            if pad_score < 0.5:
                return {"ok": False, "code": "LIVENESS_FAILED"}, 0
            if pad_threshold is not None and pad_score < pad_threshold:
                return {"ok": False, "code": "LIVENESS_UNCERTAIN"}, 0

        feat = _face_embedding(recognizer, aligned)
        if hasattr(feat, "copy"):
            feat = feat.copy()
        local_prev[index] = (pose, box, thumb)
        extracted[str(index)] = {
            "pose": [float(pose[0]), float(pose[1])],
            "box": [float(box[0]), float(box[1]), float(box[2]), float(box[3])],
            "pad_score": float(pad_score),
            "embedding_b64": encode_embedding(feat),
            "thumb_b64": encode_thumb(thumb),
        }

    return {"ok": True, "samples": extracted}, 0


def _run_attendance_pipeline(live_sources, poses, ref_embeddings_b64, ref_sources, runtime, detector_path, recognizer_path, pad_model, threshold, pad_threshold, emit_embeddings, precomputed_samples=None):
    count = 14
    pre_map = precomputed_samples if isinstance(precomputed_samples, dict) else {}
    raw_map = live_sources if isinstance(live_sources, dict) else {i: src for i, src in enumerate(live_sources)}
    detector, size_state = runtime.detector(detector_path)
    recognizer = runtime.recognizer(recognizer_path)
    expected = expected_attendance_poses(poses)

    # Phase 1: detection, quality, and incremental pose/motion checks (fail-fast).
    pad_crops = [None] * count
    aligned_crops = [None] * count
    pad_scores = [None] * count
    features = [None] * count
    front_yaw = 0.0
    front_pitch = 0.0
    prev = None
    for index in range(count):
        if str(index) in pre_map and index not in raw_map:
            pose, box, p_score, feat, thumb = _decode_precomputed_sample(pre_map[str(index)])
            pad_scores[index] = p_score
            features[index] = feat
        elif index in raw_map:
            pose, box, pad_crop, aligned, thumb = inspect_attendance_frame(
                raw_map[index], detector, recognizer, size_state=size_state, fast_max_side=_fast_side_for_attendance(index)
            )
            pad_crops[index] = pad_crop
            aligned_crops[index] = aligned
        else:
            return build_result(False, "INCOMPLETE_MULTI_FRAME_CAPTURE", frame_count=count, frame_consistent=False)
        if index == 0:
            front_yaw, front_pitch = pose
        if not check_attendance_motion_step(index, pose, box, thumb, expected, front_yaw, front_pitch, prev):
            return build_result(False, "LIVE_POSE_MISMATCH", frame_count=count, frame_consistent=False)
        prev = (pose, box, thumb)

    # Phase 2: anti-spoofing (fail-fast before extracting SFace embeddings).
    weakest = 1.0
    pad = None
    for index in range(count):
        score = pad_scores[index]
        if score is None:
            if pad is None:
                pad = runtime.pad(pad_model)
            score = _score_pad_crop(pad_crops[index], pad)
            pad_scores[index] = score
        if score < weakest:
            weakest = score
        if score < 0.5:
            return build_result(False, "LIVENESS_FAILED", frame_count=count)
    del pad_crops
    if weakest < pad_threshold:
        return build_result(False, "LIVENESS_UNCERTAIN", frame_count=count)

    # Phase 3: SFace reference loading/extraction + live embedding matching.
    references, emitted = _resolve_references(
        ref_embeddings_b64, ref_sources, detector, recognizer, size_state, emit_embeddings
    )
    for index in range(count):
        if features[index] is None:
            feat = _face_embedding(recognizer, aligned_crops[index])
            features[index] = feat.copy() if hasattr(feat, "copy") else feat
    del aligned_crops

    out = _score_attendance_features(features, poses, references, recognizer, threshold)
    if emitted is not None:
        out["computed_reference_embeddings"] = emitted
    return out


def _run_peer_snap_pipeline(live_sources, challenge, ref_embeddings_b64, ref_sources, runtime, detector_path, recognizer_path, pad_model, threshold, pad_threshold, emit_embeddings):
    count = len(live_sources)
    if count != 5:
        return build_result(False, "INCOMPLETE_MULTI_FRAME_CAPTURE", frame_count=count, frame_consistent=False)

    detector, size_state = runtime.detector(detector_path)
    recognizer = runtime.recognizer(recognizer_path)

    # Phase 1: detection, quality, geometry consistency, and motion (fail-fast).
    pad_crops = []
    aligned_crops = []
    yaws = []
    prev_box = None
    prev_thumb = None
    max_pixel_diff = 0.0
    for index, source in enumerate(live_sources):
        (yaw, _pitch), box, pad_crop, aligned, thumb = inspect_attendance_frame(
            source, detector, recognizer, size_state=size_state, fast_max_side=(480 if index == 0 else 320)
        )
        if index > 0:
            if math.hypot(box[0] - prev_box[0], box[1] - prev_box[1]) > 0.28:
                return build_result(False, "LIVE_FRAME_INCONSISTENT", frame_count=count, frame_consistent=False)
            if max(abs(box[i] - prev_box[i]) for i in (2, 3)) > 0.28:
                return build_result(False, "LIVE_FRAME_INCONSISTENT", frame_count=count, frame_consistent=False)
            diff = float(abs(thumb - prev_thumb).mean())
            if diff > max_pixel_diff:
                max_pixel_diff = diff
        yaws.append(yaw)
        prev_box = box
        prev_thumb = thumb
        pad_crops.append(pad_crop)
        aligned_crops.append(aligned)

    if max_pixel_diff < 0.20:
        return build_result(False, "LIVENESS_FAILED", frame_count=count, frame_consistent=False)

    yaw_deltas = [y - yaws[0] for y in yaws]
    yaw_span = max(yaws) - min(yaws)
    if challenge == "turn_left" and max(yaw_deltas) < 0.08 and yaw_span < 0.10:
        return build_result(False, "LIVE_POSE_MISMATCH", frame_count=count, frame_consistent=False)
    if challenge == "turn_right" and min(yaw_deltas) > -0.08 and yaw_span < 0.10:
        return build_result(False, "LIVE_POSE_MISMATCH", frame_count=count, frame_consistent=False)

    # Phase 2: anti-spoofing (fail-fast before SFace).
    pad = runtime.pad(pad_model)
    pad_ok, pad_code = _check_pad_fail_fast(pad_crops, pad, pad_threshold)
    del pad_crops
    if not pad_ok:
        return build_result(False, pad_code, frame_count=count)

    # Phase 3: SFace matching.
    references, emitted = _resolve_references(
        ref_embeddings_b64, ref_sources, detector, recognizer, size_state, emit_embeddings
    )
    features = []
    for aligned in aligned_crops:
        feat = _face_embedding(recognizer, aligned)
        features.append(feat.copy() if hasattr(feat, "copy") else feat)
    del aligned_crops

    adjacent_scores = [best_reference_score([features[i - 1]], features[i], recognizer) for i in range(1, count)]
    if min(adjacent_scores) < max(0.24, threshold - 0.08):
        out = build_result(False, "LIVE_FRAME_INCONSISTENT", min(adjacent_scores), count, frame_consistent=False)
        if emitted is not None:
            out["computed_reference_embeddings"] = emitted
        return out

    ref_scores = [best_reference_score(references, feature, recognizer) for feature in features]
    similarity = min(ref_scores)
    matched = similarity >= threshold
    code = "MATCH" if matched else "BIOMETRIC_MISMATCH"
    out = build_result(matched, code, similarity, count, frame_consistent=True, liveness_passed=True)
    if emitted is not None:
        out["computed_reference_embeddings"] = emitted
    return out


def _run_compare_pipeline(live_sources, ref_embeddings_b64, ref_sources, runtime, detector_path, recognizer_path, threshold, emit_embeddings):
    frame_count = len(live_sources)
    detector, size_state = runtime.detector(detector_path)
    recognizer = runtime.recognizer(recognizer_path)
    live_features = [face_feature(src, detector, recognizer, "LIVE", size_state=size_state) for src in live_sources]
    boxes = [box for _, box in live_features]
    frame_consistent = True
    for index, first in enumerate(boxes):
        for second in boxes[index + 1:]:
            center_distance = math.hypot(first[0] - second[0], first[1] - second[1])
            size_delta = max(abs(first[2] - second[2]), abs(first[3] - second[3]))
            if center_distance > 0.18 or size_delta > 0.20:
                frame_consistent = False
    references, emitted = _resolve_references(
        ref_embeddings_b64, ref_sources, detector, recognizer, size_state, emit_embeddings
    )
    similarities = [best_reference_score(references, feature, recognizer) for feature, _ in live_features]
    if not all(math.isfinite(value) and -1 <= value <= 1 for value in similarities):
        raise RuntimeError("Invalid similarity")
    # Report the weakest sample, matching the all-frames-must-pass decision.
    similarity = min(similarities)
    if not frame_consistent:
        out = build_result(False, "LIVE_FRAME_INCONSISTENT", similarity, frame_count, False)
    else:
        cutoff = min(1.0, threshold + 0.025)
        matched = all(value >= cutoff for value in similarities)
        code = "MATCH" if matched else ("IDENTITY_UNCERTAIN" if similarity >= threshold else "BIOMETRIC_MISMATCH")
        out = build_result(matched, code, similarity, frame_count, True)
    if emitted is not None:
        out["computed_reference_embeddings"] = emitted
    return out


def _extract_sources(req, b64_key, path_key, kind):
    if b64_key in req:
        items = req.get(b64_key)
        if not isinstance(items, list):
            raise RuntimeError("Invalid payload list")
        return [_decode_b64_bytes(item, kind) for item in items]
    if path_key in req:
        items = req.get(path_key)
        if not isinstance(items, list) or not all(isinstance(p, str) and os.path.isfile(p) for p in items):
            raise RuntimeError("Invalid path list")
        return items
    return None


_FRONTAL_COUNT = 5
_ENROLL_COUNT = 3
# Every sample belongs to at least two compared pairs, so real movement in any one
# of them shows up twice. A single pair above the limit is usually tracking error.
_MOTION_PAIRS = 2


@timed_stage("quality")
def _frontal_frame(source, detector, recognizer, state, **inspect_options):
    # Do not downsample to the 320px shortcut. YuNet's five points drive both
    # the pose gate and the full SFace alignment on the original camera image.
    inspected = inspect_attendance_frame(
        source, detector, recognizer, size_state=state, return_native_dim=True, include_thumb=False, **inspect_options
    )
    if len(inspected) == 6:
        pose, box, pad_crop, aligned, _, native_dim = inspected
    else:
        pose, box, pad_crop, aligned, _ = inspected
        native_dim = None
    if not all(math.isfinite(x) for x in (*pose, *box)):
        raise ValueError("LIVE_IMAGE_QUALITY")
    if box[2] > 0.84 or box[3] > 0.89:
        raise ValueError("LIVE_FACE_TOO_CLOSE")
    if abs(pose[0]) > 0.23 or not 0.28 <= pose[1] <= 0.80:
        raise ValueError("LIVE_POSE_MISMATCH")
    gray, focus = _validate_aligned_crop(aligned, "LIVE", native_face_dim=native_dim)
    return pose, box, pad_crop, aligned, gray, focus


def _has_specular_eye_glare(aligned_gray, aligned_bgr=None):
    """Detect localized specular glare on eyeglass lenses without flagging normal bright scenes or noise."""
    if np is None or aligned_gray is None or getattr(aligned_gray, "shape", None) != (112, 112):
        return False, False
    smoothed = cv2.GaussianBlur(aligned_gray, (3, 3), 0)
    lower_face = smoothed[64:96, 30:82]
    lower_median = float(np.median(lower_face))
    if lower_median >= 205.0:
        return False, False
    severe = False
    moderate = False
    for eye in (smoothed[44:60, 24:52], smoothed[44:60, 60:88]):
        hot_frac = float(np.mean(eye >= 238))
        p95 = float(np.percentile(eye, 95))
        if hot_frac >= 0.36 and (p95 - lower_median) >= 75.0:
            severe = True
            moderate = True
        elif hot_frac >= 0.14 and (p95 - lower_median) >= 65.0:
            moderate = True
    if not moderate and aligned_bgr is not None and getattr(aligned_bgr, "shape", None) == (112, 112, 3):
        bgr_s = cv2.GaussianBlur(aligned_bgr, (5, 5), 0).astype(np.float32)
        lf = bgr_s[64:96, 30:82]
        lf_gr_map = lf[:, :, 1] - lf[:, :, 2]
        lf_br_map = lf[:, :, 0] - lf[:, :, 2]
        if float(np.std(lf_gr_map)) < 18.0 and float(np.std(lf_br_map)) < 18.0:
            lf_gr = float(np.median(lf_gr_map))
            lf_br = float(np.median(lf_br_map))
            for eye in (bgr_s[44:60, 24:52], bgr_s[44:60, 60:88]):
                gr = (eye[:, :, 1] - eye[:, :, 2]) - lf_gr
                br = (eye[:, :, 0] - eye[:, :, 2]) - lf_br
                peak = np.maximum(eye[:, :, 1], eye[:, :, 0])
                if float(np.mean(((gr >= 22.0) | (br >= 26.0)) & (peak >= 145.0))) >= 0.10:
                    moderate = True
                    break
    return severe, moderate


def _select_motion_points(first):
    """Ensure tracking points include brow/cheek/mouth skin so rigid eyeglass rims cannot dominate RANSAC."""
    if np is not None and getattr(first, "shape", None) == (112, 112):
        mask = np.full((112, 112), 255, dtype=np.uint8)
        mask[38:63, :] = 0
        skin_pts = cv2.goodFeaturesToTrack(first, 55, .01, 5, mask=mask, blockSize=5)
        full_pts = cv2.goodFeaturesToTrack(first, 45, .01, 5, blockSize=5)
        if skin_pts is not None and full_pts is not None:
            combined = list(skin_pts)
            skin_xy = skin_pts.reshape(-1, 2)
            for pt in full_pts:
                xy = pt.reshape(2)
                if np.min(np.linalg.norm(skin_xy - xy, axis=1)) >= 4.0:
                    combined.append(pt)
            return np.array(combined[:90], dtype=np.float32)
        if skin_pts is not None:
            return skin_pts
        if full_pts is not None:
            return full_pts
    return cv2.goodFeaturesToTrack(first, 90, .01, 5, blockSize=5)


def _prepare_motion_anchor(first):
    """Precompute low-light flow gain and Shi-Tomasi features once for a reference frame."""
    flow_gain = None
    adj = first
    if np is not None and getattr(first, "shape", None) == (112, 112):
        core_mean = float(first[24:102, 18:94].mean())
        if 18.0 <= core_mean < 75.0:
            flow_gain = min(2.1, 96.0 / core_mean)
            adj = cv2.convertScaleAbs(first, alpha=flow_gain, beta=0)
    return adj, flow_gain, _select_motion_points(adj)


def _local_motion(first, current, prepared=None):
    """Measure non-planar change, in pixels, after removing camera/flat-image motion.

    This is a veto for ambiguous sequences, not a substitute for MN3. A replay
    of a real moving face can also contain local motion.
    """
    if prepared is not None:
        first_adj, flow_gain, points = prepared
        if flow_gain is not None and np is not None and getattr(current, "shape", None) == (112, 112):
            current = cv2.convertScaleAbs(current, alpha=flow_gain, beta=0)
        first = first_adj
    else:
        if np is not None and getattr(first, "shape", None) == (112, 112) and getattr(current, "shape", None) == (112, 112):
            core_mean = float(first[24:102, 18:94].mean())
            if 18.0 <= core_mean < 75.0:
                flow_gain = min(2.1, 96.0 / core_mean)
                first = cv2.convertScaleAbs(first, alpha=flow_gain, beta=0)
                current = cv2.convertScaleAbs(current, alpha=flow_gain, beta=0)
        points = _select_motion_points(first)
    if points is None or len(points) < 12:
        return None
    opts = dict(winSize=(13, 13), maxLevel=2)
    forward, ok, _ = cv2.calcOpticalFlowPyrLK(first, current, points, None, **opts)
    if forward is None or ok is None:
        return None
    back, reverse_ok, _ = cv2.calcOpticalFlowPyrLK(current, first, forward, None, **opts)
    if back is None or reverse_ok is None:
        return None
    error = np.linalg.norm((back - points).reshape(-1, 2), axis=1)
    keep = (ok.ravel() == 1) & (reverse_ok.ravel() == 1) & (error < 1.)
    if keep.sum() < max(12, len(points) // 2):
        return None
    src, dst = points[keep], forward[keep]
    transform, inliers = cv2.findHomography(src, dst, cv2.RANSAC, 1.0)
    if transform is None or inliers is None or inliers.sum() < 12 or not np.isfinite(transform).all():
        return None
    residual = dst - cv2.perspectiveTransform(src, transform)
    return float(np.percentile(np.linalg.norm(residual.reshape(-1, 2), axis=1), 75))


def _exposure_matched_motion(anchor, gray, prepared=None):
    """Recheck apparent motion after removing a global change in light or gain."""
    mean, std = cv2.meanStdDev(gray)
    if std[0, 0] <= 0:
        return None
    target, contrast = cv2.meanStdDev(anchor)
    gain = float(contrast[0, 0] / std[0, 0])
    offset = float(target[0, 0] - gain * mean[0, 0])
    corrected = cv2.addWeighted(gray, gain, gray, 0., offset)
    return _local_motion(anchor, corrected, prepared=prepared)


@timed_stage("liveness")
def check_frontal_sequence(samples):
    """Reject frozen, repeated, planar-only, discontinuous or untrackable bursts."""
    previous = None
    anchor = samples[0][4]
    anchor_prepared = _prepare_motion_anchor(anchor)
    min_tracked = len(samples) // 2
    tracked = 0
    confirmed = 0

    def corroborates(first, second, change, prepared=None):
        # A shifted still with auto-exposure variation produced >.20 px of
        # apparent flow. The same pair must clear both checks. Never use
        # corrected pixels for PAD, SFace, or to rescue a weak pair.
        if change < .20 or confirmed >= _MOTION_PAIRS:
            return False
        corrected = _exposure_matched_motion(first, second, prepared=prepared)
        return corrected is not None and math.isfinite(corrected) and corrected >= .20

    for i, (pose, box, _, _, gray, _) in enumerate(samples):
        if previous is not None:
            if math.hypot(box[0] - previous[0], box[1] - previous[1]) > .16 or max(
                    abs(box[j] - previous[j]) for j in (2, 3)) > .16:
                raise ValueError("LIVE_FRAME_INCONSISTENT")
            if any(cv2.norm(gray, old[4], cv2.NORM_L1) / gray.size < .30 for old in samples[:i]):
                raise ValueError("LIVENESS_FAILED")
            if tracked < min_tracked or confirmed < _MOTION_PAIRS:
                change = _local_motion(anchor, gray, prepared=anchor_prepared)
                if change is not None and math.isfinite(change):
                    tracked += 1
                    confirmed += corroborates(anchor, gray, change, prepared=anchor_prepared)
        previous = box
    # If anchor comparisons were inconclusive (e.g. blink/nod occurred between frames 1 and 2
    # or frame 0 had brief lens glare), check consecutive non-anchor pairs under the exact same veto.
    if confirmed < _MOTION_PAIRS and len(samples) >= 3:
        for i in range(2, len(samples)):
            if tracked >= min_tracked and confirmed >= _MOTION_PAIRS:
                break
            prev_gray, gray = samples[i - 1][4], samples[i][4]
            prev_prepared = _prepare_motion_anchor(prev_gray)
            change = _local_motion(prev_gray, gray, prepared=prev_prepared)
            if change is not None and math.isfinite(change):
                tracked += 1
                confirmed += corroborates(prev_gray, gray, change, prepared=prev_prepared)
    # Static, translated test portraits had residuals up to 0.17px. Insufficient
    # evidence is uncertain, even if all individual MN3 scores are high. Too few
    # trackable pairs is an image problem. Tracked but still is a movement problem.
    if tracked < min_tracked:
        raise ValueError("LIVENESS_UNCERTAIN")
    if confirmed < _MOTION_PAIRS:
        raise ValueError("LIVENESS_MOTION_INSUFFICIENT")


@timed_stage("embedding")
def _face_embedding(recognizer, aligned):
    return recognizer.feature(normalize_face_lighting(aligned))


def _checked_feature(recognizer, aligned):
    feature = _face_embedding(recognizer, aligned)
    if feature is None or feature.shape != (1, _EMBEDDING_FLOATS) or not _valid_embedding(feature):
        raise ValueError("EMBEDDING_GENERATION_FAILED")
    return feature.copy()


def _frontal_sample(source, detector, recognizer, state, pad, pad_threshold, enforce_full_threshold=True):
    context = isinstance(pad, ContextPad)
    options = {"make_pad_crops": pad.crops} if context else {}
    pose, box, crop, aligned, gray, focus = _frontal_frame(source, detector, recognizer, state, **options)
    severe_glare, moderate_gray_glare = _has_specular_eye_glare(gray)
    if severe_glare:
        raise ValueError("LIVE_FACE_GLARE")
    score = pad.score(crop, hard_fail_below=0.35) if context else _score_pad_crop(crop, pad)
    min_frame_pad = pad_threshold if enforce_full_threshold else max(0.5, pad_threshold - 0.12)
    if score < min_frame_pad:
        moderate_glare = moderate_gray_glare or (score >= 0.35 and _has_specular_eye_glare(gray, aligned)[1])
        if moderate_glare and score >= 0.35:
            raise ValueError("LIVE_FACE_GLARE")
        raise ValueError("LIVENESS_FAILED" if score < .5 else "LIVENESS_UNCERTAIN")
    return pose, box, score, aligned, gray, focus


def _encode_frontal_sample(sample, recognizer):
    pose, box, score, aligned, gray, _ = sample
    return {
        "pose": list(pose), "box": list(box), "pad_score": score,
        "embedding_b64": encode_embedding(_checked_feature(recognizer, aligned)),
        "aligned_gray": base64.b64encode(gray.tobytes()).decode("ascii"),
    }


def _read_frontal_sample(item, pad_threshold):
    if not isinstance(item, dict) or len(item.get("aligned_gray", "")) != 4 * math.ceil(112 * 112 / 3):
        raise RuntimeError("Invalid cached frontal sample")
    gray = np.frombuffer(base64.b64decode(item["aligned_gray"], validate=True), dtype=np.uint8).reshape(112, 112)
    pose, box, score = item["pose"], item["box"], item["pad_score"]
    if (len(pose) != 2 or len(box) != 4 or not all(math.isfinite(v) for v in (*pose, *box, score))
            or not pad_threshold <= score <= 1 or abs(pose[0]) > .23 or not .28 <= pose[1] <= .80):
        raise RuntimeError("Invalid cached frontal geometry or PAD")
    return pose, box, score, None, gray, None


def _sample_fusion_weight(sample):
    """Weight a live frame by denoised aligned sharpness and frontal pose symmetry (chunk-identical)."""
    pose = sample[0]
    gray = sample[4]
    sharpness = 24.0
    if np is not None and gray is not None and getattr(gray, "shape", None) == (112, 112):
        sharpness = max(6.0, min(140.0, denoised_aligned_blur_variance(gray)))
    pose_weight = max(0.30, 1.0 - 1.4 * abs(float(pose[0])) - 0.8 * abs(float(pose[1]) - 0.52))
    return max(0.15, sharpness * pose_weight)


def _fuse_embeddings(features, weights=None):
    """Compute quality-weighted L2-normalized multi-frame prototype on the unit hypersphere."""
    if np is None or not features:
        return features[0] if features else None
    units = []
    valid_w = []
    for idx, feat in enumerate(features):
        arr = np.asarray(feat, dtype=np.float64).reshape(-1)
        if arr.size != _EMBEDDING_FLOATS or not np.isfinite(arr).all():
            return features[0]
        norm = float(np.linalg.norm(arr))
        if not math.isfinite(norm) or norm <= 0.0:
            return features[0]
        units.append(arr / norm)
        w = float(weights[idx]) if weights is not None and idx < len(weights) else 1.0
        valid_w.append(w if math.isfinite(w) and w > 0.0 else 1.0)
    w_sum = sum(valid_w)
    combined = sum((w / w_sum) * u for w, u in zip(valid_w, units))
    c_norm = float(np.linalg.norm(combined))
    if not math.isfinite(c_norm) or c_norm <= 0.0:
        return features[0]
    fused = (combined / c_norm).astype(np.float32).reshape(1, _EMBEDDING_FLOATS)
    return fused if _valid_embedding(fused.reshape(-1)) else features[0]


def _with_enrolled_centroid(references, enrolled_count):
    """Append the L2-normalized centroid of distinct enrolled anchors so multi-sample SNR improves."""
    if np is None or not isinstance(enrolled_count, int) or enrolled_count < 2 or len(references) < 2:
        return references
    anchors = references[:min(enrolled_count, len(references))]
    if all(np.allclose(anchors[0], other, rtol=1e-4, atol=1e-5) for other in anchors[1:]):
        return references
    centroid = _fuse_embeddings(anchors)
    if centroid is None or any(np.allclose(centroid, ref, rtol=1e-4, atol=1e-5) for ref in references):
        return references
    return [*references, centroid]


def _frontal_pipeline(req, runtime, sources, ref_sources=None, cached=None):
    """One frontal protocol for enrollment, login, self check-in and local Peer Snap."""
    mode = req["mode"]
    enrolling = mode == "enroll_frontal"
    threshold = float(req["threshold"])
    pad_threshold = float(req["pad_threshold"])
    if not (0 < threshold <= 1 and .5 < pad_threshold <= 1 and req.get("pad_model")):
        raise RuntimeError("Invalid matcher configuration")
    count = _ENROLL_COUNT if enrolling else _FRONTAL_COUNT
    raw = sources if isinstance(sources, dict) else dict(enumerate(sources))
    if cached is not None and not isinstance(cached, dict):
        raise RuntimeError("Invalid cached sample map")
    pre = {int(k): v for k, v in (cached or {}).items()}
    indices = set(raw) | set(pre)
    if mode == "extract_samples":
        if not indices.issubset(range(count)) or not 1 <= len(raw) <= 3 or pre:
            raise ValueError("INCOMPLETE_MULTI_FRAME_CAPTURE")
    elif indices != set(range(count)) or set(raw) & set(pre):
        raise ValueError("INCOMPLETE_MULTI_FRAME_CAPTURE")
    if len(set(raw.values())) != len(raw):
        raise ValueError("LIVENESS_FAILED")
    detector, state = runtime.detector(req["detector_model"])
    recognizer = runtime.recognizer(req["recognizer_model"])
    context_models = req.get("pad_context_models")
    if context_models is None:
        pad = runtime.pad(req["pad_model"])
    elif valid_models(context_models):
        pad = ContextPad({name: runtime.context_net(path) for name, path in context_models.items()})
    else:
        raise RuntimeError("Invalid context model configuration")
    samples = []
    for i in sorted(indices):
        if i in pre:
            sample = _read_frontal_sample(pre[i], pad_threshold)
        else:
            sample = _frontal_sample(
                raw[i], detector, recognizer, state, pad, pad_threshold,
                enforce_full_threshold=(mode == "extract_samples"),
            )
        samples.append(sample)
    if mode == "extract_samples":
        return {"ok": True, "samples": {
            str(i): _encode_frontal_sample(sample, recognizer)
            for i, sample in zip(sorted(indices), samples)
        }}

    pad_scores = sorted(float(s[2]) for s in samples)
    median_pad = pad_scores[len(pad_scores) // 2]
    mean_pad = sum(pad_scores) / len(pad_scores)
    if median_pad < pad_threshold or mean_pad < max(0.5, pad_threshold - 0.03):
        for s in samples:
            if s[3] is not None and s[4] is not None and _has_specular_eye_glare(s[4], s[3])[1]:
                raise ValueError("LIVE_FACE_GLARE")
        raise ValueError("LIVENESS_UNCERTAIN")

    check_frontal_sequence(samples)
    features = [decode_embedding(pre[i]["embedding_b64"]) if i in pre else _checked_feature(recognizer, s[3])
                for i, s in enumerate(samples)]
    if enrolling:
        # Check every pair first. Keep the sharpest frame as primary [0] and place the most
        # pose/expression-diverse companion in [1] so both pinned cache anchors span the user's look.
        pair_scores = {}
        for i, first in enumerate(features):
            for j in range(i + 1, count):
                pair_score = best_reference_score([first], features[j], recognizer)
                if pair_score < threshold:
                    raise ValueError("PROFILE_IDENTITY_MISMATCH")
                pair_scores[(i, j)] = pair_scores[(j, i)] = pair_score
        best = max(range(count), key=lambda i: samples[i][5])
        others = sorted((i for i in range(count) if i != best), key=lambda i: pair_scores[(best, i)])
        ordered = [best, *others]
        return {"valid": True, "code": "PROFILE_READY", "liveness_passed": True,
                "frame_count": count, "reference_index": best,
                "computed_reference_embeddings": [encode_embedding(features[i]) for i in ordered]}

    references, emitted = _resolve_references(
        req.get("reference_embeddings"), ref_sources, detector, recognizer, state,
        req.get("emit_reference_embeddings") is True
    )
    enrolled_count = req.get("enrolled_reference_count", len(references) if emitted is not None else 1)
    if not isinstance(enrolled_count, int) or not 1 <= enrolled_count <= len(references):
        raise RuntimeError("Invalid enrolled reference count")

    eval_refs = references if mode == "peer_snap" else _with_enrolled_centroid(references, enrolled_count)
    enrolled_only = references[:enrolled_count]
    if len(eval_refs) > enrolled_count and eval_refs[:enrolled_count] == enrolled_only:
        enrolled_frame_scores = [best_reference_score(enrolled_only, f, recognizer) for f in features]
        extra_refs = eval_refs[enrolled_count:]
        ref_scores = [max(es, best_reference_score(extra_refs, f, recognizer))
                      for es, f in zip(enrolled_frame_scores, features)]
    else:
        ref_scores = [best_reference_score(eval_refs, f, recognizer) for f in features]
        enrolled_frame_scores = ref_scores if enrolled_count == len(eval_refs) else None
    adjacent = [best_reference_score([a], b, recognizer) for a, b in zip(features, features[1:])]
    fusion_weights = [_sample_fusion_weight(s) for s in samples]
    fused_live = None
    if mode == "peer_snap":
        # Keep the separate peer policy and its original configured decision boundaries.
        if min(adjacent) < max(.24, threshold - .08):
            return build_result(False, "LIVE_FRAME_INCONSISTENT", min(adjacent), count, frame_consistent=False)
        score = min(ref_scores)
        cutoff = threshold
    else:
        anchors = [best_reference_score([features[0]], feat, recognizer) for feat in features[2:]]
        raw_min_score = min(ref_scores + anchors + adjacent)
        cutoff = min(1., threshold + .025)
        score = raw_min_score
        # When liveness motion (blink/nod) or appearance/lighting shifts dip a single frame below cutoff,
        # evaluate the quality-weighted 5-frame fused prototype while strictly requiring continuous
        # intra-burst identity chaining and a hard per-frame floor against splicing or impostors.
        if raw_min_score < cutoff and count >= 3:
            sorted_refs = sorted(ref_scores)
            per_frame_floor = max(0.30, threshold - 0.055)
            intra_consistent = min(adjacent) >= cutoff and min(anchors) >= threshold
            if intra_consistent and sorted_refs[0] >= per_frame_floor and sorted_refs[1] >= threshold:
                fused_live = _fuse_embeddings(features, fusion_weights)
                if fused_live is not None and np is not None and not all(
                        np.allclose(features[0], other, rtol=1e-4, atol=1e-5) for other in features[1:]):
                    fused_score = best_reference_score(eval_refs, fused_live, recognizer)
                else:
                    fused_score = sum(w * s for w, s in zip(fusion_weights, ref_scores)) / sum(fusion_weights)
                if sorted_refs[1] >= cutoff and fused_score >= cutoff:
                    score = min(fused_score, sorted_refs[1], min(adjacent))
                elif sorted_refs[0] >= threshold and sorted_refs[len(sorted_refs) // 2] >= threshold + 0.012 and fused_score >= cutoff:
                    score = min(fused_score, min(adjacent))
    code = "MATCH" if score >= cutoff else ("IDENTITY_UNCERTAIN" if score >= threshold else "BIOMETRIC_MISMATCH")
    out = build_result(code == "MATCH", code, score, count, liveness_passed=True)
    if emitted is not None:
        out["computed_reference_embeddings"] = emitted
    rivals = req.get("rival_embeddings")
    if rivals:
        # A confirmed twin's saved faces. The caller decides if this face is far enough from them.
        rivals = [decode_embedding(value) for value in rivals]
        if enrolled_frame_scores is None:
            enrolled_frame_scores = [best_reference_score(enrolled_only, f, recognizer) for f in features]
        out["twin_margin"] = sum(es - best_reference_score(rivals, f, recognizer)
                                 for es, f in zip(enrolled_frame_scores, features)) / count
        # No recent look is kept for twins, so one can never drift into the other.
        return out
    # A recent look may join the references only if it strongly matches the enrolled
    # scan itself. Matching an earlier recent look is not enough, or the references
    # could walk away from the enrolled person one sign-in at a time.
    refresh_cutoff = max(0.52, cutoff + 0.14)
    if mode != "peer_snap" and code == "MATCH" and score >= refresh_cutoff:
        enrolled_scores = sorted(enrolled_frame_scores if enrolled_frame_scores is not None
                                 else (best_reference_score(enrolled_only, f, recognizer) for f in features))
        if enrolled_scores[0] >= cutoff and (
            enrolled_scores[0] >= refresh_cutoff
            or (len(enrolled_scores) >= 5 and enrolled_scores[1] >= refresh_cutoff)
        ):
            if fused_live is None:
                fused_live = _fuse_embeddings(features, fusion_weights)
            candidate_live = fused_live if fused_live is not None else features[
                max(range(count), key=lambda i: float(samples[i][5]) if samples[i][5] is not None else fusion_weights[i])
            ]
            if (enrolled_scores[0] >= refresh_cutoff
                    or best_reference_score(enrolled_only, candidate_live, recognizer) >= refresh_cutoff):
                out["adaptive_live_embedding"] = encode_embedding(candidate_live)
    return out


def _handle_request(req, runtime):
    """Execute one structured JSON request against a reusable MatcherRuntime."""
    if not isinstance(req, dict):
        return build_result(False, "MATCHER_UNAVAILABLE"), 2
    mode = req.get("mode")
    detector_path = req.get("detector_model")
    recognizer_path = req.get("recognizer_model")

    try:
        if mode == "validate_profile":
            detector, size_state = runtime.detector(detector_path)
            recognizer = runtime.recognizer(recognizer_path)
            if "image_b64" in req:
                source = _decode_b64_bytes(req.get("image_b64"), "PROFILE")
            elif isinstance(req.get("image_path"), str) and os.path.isfile(req["image_path"]):
                source = req["image_path"]
            else:
                return {"valid": False, "code": "PROFILE_IMAGE_UNREADABLE"}, 0
            return _validate_profile_source(
                source, detector, recognizer, size_state=size_state,
                emit_embeddings=bool(req.get("emit_reference_embeddings", False)),
            )

        if mode == "enroll_frontal":
            sources = _extract_sources(req, "frames_b64", "frame_paths", "PROFILE")
            return _frontal_pipeline(req, runtime, sources), 0

        if mode == "validate_views":
            threshold = float(req.get("threshold", 0))
            detector, size_state = runtime.detector(detector_path)
            recognizer = runtime.recognizer(recognizer_path)
            sources = _extract_sources(req, "frames_b64", "frame_paths", "PROFILE")
            if sources is None or len(sources) != 3:
                return {"valid": False, "code": "PROFILE_IMAGE_QUALITY"}, 0
            return _validate_view_sources(
                sources, detector, recognizer, threshold, size_state=size_state,
                emit_embeddings=bool(req.get("emit_reference_embeddings", False)),
            )

        if mode == "shadow_liveness":
            import face_shadow_liveness
            return face_shadow_liveness.run(req, runtime, sys.modules[__name__])

        if mode == "head_turns":
            import face_head_turn
            return face_head_turn.run(req, runtime, sys.modules[__name__])

        if mode == "extract_samples":
            raw_map_in = req.get("frames_by_index")
            if not isinstance(raw_map_in, dict) or not 1 <= len(raw_map_in) <= 3:
                return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
            frames_by_index = {}
            for k, v in raw_map_in.items():
                try:
                    idx = int(k)
                except (TypeError, ValueError):
                    return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
                if not 0 <= idx < 14:
                    return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
                frames_by_index[idx] = _decode_b64_bytes(v, "LIVE")
            poses = req.get("poses")
            pad_model = req.get("pad_model")
            pad_threshold = float(req.get("pad_threshold", 0.90)) if pad_model else None
            if poses == ["front"] * _FRONTAL_COUNT:
                return _frontal_pipeline(req, runtime, frames_by_index), 0
            if poses is not None and (
                not isinstance(poses, list) or len(poses) != 5 or poses[0] != "front"
                or set(poses[1:]) != {"left", "right", "up", "down"}
            ):
                return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
            if pad_threshold is not None and (not math.isfinite(pad_threshold) or not 0.5 < pad_threshold <= 1):
                return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
            return _run_extract_samples(
                frames_by_index, poses, pad_model, pad_threshold, runtime,
                detector_path, recognizer_path,
                front_pose=req.get("front_pose"), prev_samples=req.get("prev_samples"),
            )

        if mode not in ("attendance", "peer_snap", "compare"):
            return build_result(False, "MATCHER_UNAVAILABLE"), 2

        threshold = float(req.get("threshold", 0))
        if not math.isfinite(threshold) or not 0 < threshold <= 1:
            return build_result(False, "MATCHER_UNAVAILABLE"), 2

        precomputed_samples = req.get("precomputed_samples") if mode == "attendance" else None
        live_sources = None
        if mode == "attendance" and isinstance(req.get("frames_by_index"), dict):
            raw_map_in = req.get("frames_by_index")
            live_sources = {}
            for k, v in raw_map_in.items():
                try:
                    idx = int(k)
                except (TypeError, ValueError):
                    return build_result(False, "MATCHER_UNAVAILABLE"), 2
                if not 0 <= idx < 14:
                    return build_result(False, "MATCHER_UNAVAILABLE"), 2
                live_sources[idx] = _decode_b64_bytes(v, "LIVE")
        else:
            live_sources = _extract_sources(req, "frames_b64", "frame_paths", "LIVE")
            if not live_sources:
                return build_result(False, "MATCHER_UNAVAILABLE"), 2

        ref_embeddings_b64 = req.get("reference_embeddings")
        ref_sources = None
        if ref_embeddings_b64 is None:
            ref_sources = _extract_sources(req, "references_b64", "reference_paths", "PROFILE")
            if not ref_sources or not 1 <= len(ref_sources) <= 3:
                return build_result(False, "MATCHER_UNAVAILABLE"), 2
        elif not isinstance(ref_embeddings_b64, list) or not 1 <= len(ref_embeddings_b64) <= 3:
            return build_result(False, "MATCHER_UNAVAILABLE"), 2

        if ((mode == "attendance" and req.get("poses") == ["front"] * _FRONTAL_COUNT)
                or (mode == "peer_snap" and req.get("challenge") == "front")):
            return _frontal_pipeline(req, runtime, live_sources, ref_sources, precomputed_samples), 0

        emit_embeddings = bool(req.get("emit_reference_embeddings", False))

        if mode == "attendance":
            poses = req.get("poses")
            pad_model = req.get("pad_model")
            pad_threshold = float(req.get("pad_threshold", 0))
            total_covered = (
                len(set(live_sources.keys()) | {int(k) for k in precomputed_samples.keys()})
                if isinstance(live_sources, dict) and isinstance(precomputed_samples, dict)
                else (len(live_sources) if isinstance(live_sources, list) else len(live_sources))
            )
            if (
                not isinstance(poses, list)
                or len(poses) != 5
                or poses[0] != "front"
                or set(poses[1:]) != {"left", "right", "up", "down"}
                or not math.isfinite(pad_threshold)
                or not 0.5 < pad_threshold <= 1
                or total_covered != 14
            ):
                return build_result(False, "MATCHER_UNAVAILABLE"), 2
            return (
                _run_attendance_pipeline(
                    live_sources, poses, ref_embeddings_b64, ref_sources, runtime,
                    detector_path, recognizer_path, pad_model, threshold, pad_threshold, emit_embeddings,
                    precomputed_samples=precomputed_samples,
                ),
                0,
            )

        if mode == "peer_snap":
            challenge = req.get("challenge")
            pad_model = req.get("pad_model")
            pad_threshold = float(req.get("pad_threshold", 0))
            if (
                challenge not in _VALID_PEER_CHALLENGES
                or not math.isfinite(pad_threshold)
                or not 0.5 < pad_threshold <= 1
                or len(live_sources) != 5
            ):
                return build_result(False, "MATCHER_UNAVAILABLE"), 2
            return (
                _run_peer_snap_pipeline(
                    live_sources, challenge, ref_embeddings_b64, ref_sources, runtime,
                    detector_path, recognizer_path, pad_model, threshold, pad_threshold, emit_embeddings,
                ),
                0,
            )

        if len(live_sources) not in (1, 2, 3):
            return build_result(False, "MATCHER_UNAVAILABLE"), 2
        return (
            _run_compare_pipeline(
                live_sources, ref_embeddings_b64, ref_sources, runtime,
                detector_path, recognizer_path, threshold, emit_embeddings,
            ),
            0,
        )
    except ValueError as exc:
        if mode in ("validate_profile", "validate_views", "enroll_frontal"):
            return {"valid": False, "code": str(exc)}, 0
        if mode in ("extract_samples", "shadow_liveness", "head_turns"):
            return {"ok": False, "code": str(exc)}, 0
        return build_result(False, str(exc)), 0
    except Exception:
        if mode in ("validate_profile", "validate_views", "enroll_frontal"):
            return {"valid": False, "code": "MATCHER_UNAVAILABLE"}, 2
        if mode in ("extract_samples", "shadow_liveness", "head_turns"):
            return {"ok": False, "code": "MATCHER_UNAVAILABLE"}, 2
        return build_result(False, "MATCHER_UNAVAILABLE"), 2


def handle_request(req, runtime):
    if not isinstance(req, dict) or req.get("_collect_stage_timings") is not True:
        return _handle_request(req, runtime)
    with collect_stages() as times:
        payload, status = _handle_request(req, runtime)
    if isinstance(payload, dict):
        payload["_stage_timings_ms"] = milliseconds(times)
    return payload, status


def _read_line_limited(conn, max_bytes):
    chunks = []
    total = 0
    while total < max_bytes:
        chunk = conn.recv(min(65536, max_bytes - total))
        if not chunk:
            break
        nl = chunk.find(b"\n")
        if nl != -1:
            chunks.append(chunk[:nl])
            return b"".join(chunks)
        chunks.append(chunk)
        total += len(chunk)
    if total >= max_bytes:
        raise RuntimeError("Request too large")
    return b"".join(chunks)


def _prewarm_daemon_models(runtime):
    """Preload and thread-tune default ONNX models right after socket listen so the first scan has zero cold load."""
    det_path = os.environ.get("FACE_MATCH_DETECTOR_MODEL", "/opt/face-models/yunet.onnx")
    rec_path = os.environ.get("FACE_MATCH_RECOGNIZER_MODEL", "/opt/face-models/sface.onnx")
    pad_path = os.environ.get("FACE_ATTENDANCE_PAD_MODEL", "/opt/face-models/anti-spoof-mn3.onnx")
    v2_path = os.environ.get("FACE_SHADOW_MODEL_V2", "/opt/face-models/minifasnet-v2.onnx")
    v1se_path = os.environ.get("FACE_SHADOW_MODEL_V1SE", "/opt/face-models/minifasnet-v1se.onnx")
    try:
        if os.path.isfile(det_path) and os.path.isfile(rec_path):
            runtime.detector(det_path)
            runtime.recognizer(rec_path)
            if os.path.isfile(pad_path):
                runtime.pad(pad_path)
                if os.environ.get("FACE_MATCH_THREADS", "").strip().lower() == "adaptive":
                    runtime.tune_cpu(det_path, rec_path, pad_path)
            for ctx_path in (v2_path, v1se_path):
                if os.path.isfile(ctx_path):
                    runtime.context_net(ctx_path)
    except Exception:
        pass


def serve_unix_socket(socket_path, idle_unload=1800):
    """Run a single-worker JSON-lines Unix socket server with idle model unloading."""
    if not hasattr(socket, "AF_UNIX"):
        sys.stderr.write("AF_UNIX sockets are unsupported on this platform.\n")
        return 2

    configure_threads()
    runtime = MatcherRuntime()
    running = True

    def _stop(_signum, _frame):
        nonlocal running
        running = False

    signal.signal(signal.SIGTERM, _stop)
    signal.signal(signal.SIGINT, _stop)

    parent = os.path.dirname(socket_path)
    if parent:
        os.makedirs(parent, mode=0o700, exist_ok=True)
    if os.path.exists(socket_path):
        os.unlink(socket_path)

    server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    try:
        server.bind(socket_path)
        os.chmod(socket_path, 0o600)
        server.listen(32)
        _prewarm_daemon_models(runtime)
        server.settimeout(5.0)
        while running:
            try:
                conn, _ = server.accept()
            except socket.timeout:
                runtime.maybe_unload(idle_unload)
                continue
            except OSError:
                if not running:
                    break
                continue
            try:
                conn.settimeout(15.0)
                raw = _read_line_limited(conn, _MAX_SOCKET_REQUEST_BYTES)
                if raw:
                    req = json.loads(raw.decode("utf-8"))
                    if (os.environ.get("FACE_MATCH_THREADS", "").strip().lower() == "adaptive"
                            and isinstance(req, dict) and req.get("mode") in
                            ("enroll_frontal", "extract_samples", "attendance", "peer_snap")
                            and all(isinstance(req.get(key), str) and os.path.isfile(req[key])
                                    for key in ("detector_model", "recognizer_model", "pad_model"))):
                        # The socket worker handles requests serially. Calibration
                        # uses generated arrays and restores the detector size.
                        try:
                            runtime.tune_cpu(req["detector_model"], req["recognizer_model"], req["pad_model"])
                        except Exception:
                            cv2.setNumThreads(1)
                    payload, _ = handle_request(req, runtime)
                    conn.sendall((json.dumps(payload, separators=(",", ":")) + "\n").encode("utf-8"))
            except Exception:
                try:
                    conn.sendall((json.dumps(build_result(False, "MATCHER_UNAVAILABLE")) + "\n").encode("utf-8"))
                except Exception:
                    pass
            finally:
                try:
                    conn.close()
                except Exception:
                    pass
    finally:
        runtime.unload()
        try:
            server.close()
        except Exception:
            pass
        try:
            if os.path.exists(socket_path):
                os.unlink(socket_path)
        except OSError:
            pass
    return 0


def main():
    if len(sys.argv) == 2 and sys.argv[1] == "--stdin-json":
        try:
            configure_threads()
            raw = sys.stdin.buffer.read(_MAX_SOCKET_REQUEST_BYTES + 1)
            if not raw or len(raw) > _MAX_SOCKET_REQUEST_BYTES:
                print(json.dumps(build_result(False, "MATCHER_UNAVAILABLE")))
                return 2
            req = json.loads(raw.decode("utf-8"))
            payload, exit_code = handle_request(req, MatcherRuntime())
            print(json.dumps(payload, separators=(",", ":")))
            return exit_code
        except Exception:
            print(json.dumps(build_result(False, "MATCHER_UNAVAILABLE")))
            return 2

    if len(sys.argv) >= 3 and sys.argv[1] == "--serve":
        socket_path = sys.argv[2]
        idle_unload = 1800
        if len(sys.argv) == 5 and sys.argv[3] == "--idle-unload":
            try:
                idle_unload = max(0, int(sys.argv[4]))
            except ValueError:
                idle_unload = 1800
        return serve_unix_socket(socket_path, idle_unload=idle_unload)

    if len(sys.argv) == 5 and sys.argv[1] == "--validate-profile":
        return validate_profile_image(sys.argv[2], sys.argv[3], sys.argv[4])

    if len(sys.argv) == 8 and sys.argv[1] == "--validate-views":
        return validate_views(sys.argv[2:5], sys.argv[5], sys.argv[6], sys.argv[7])

    arguments = sys.argv[1:]
    poses = None
    peer_challenge = None
    pad_model = None
    pad_threshold = None
    if arguments and arguments[0] == "--attendance":
        if len(arguments) < 4:
            result(False, "MATCHER_UNAVAILABLE")
            return 2
        poses = arguments[1].split(",")
        pad_model = arguments[2]
        try:
            pad_threshold = float(arguments[3])
        except ValueError:
            pad_threshold = 0
        if len(poses) != 5 or poses[0] != "front" or set(poses[1:]) != {"left", "right", "up", "down"} or not 0.5 < pad_threshold <= 1:
            result(False, "MATCHER_UNAVAILABLE")
            return 2
        arguments = arguments[4:]
    elif arguments and arguments[0] == "--peer-snap":
        if len(arguments) < 4:
            result(False, "MATCHER_UNAVAILABLE")
            return 2
        peer_challenge = arguments[1]
        pad_model = arguments[2]
        try:
            pad_threshold = float(arguments[3])
        except ValueError:
            pad_threshold = 0
        if peer_challenge not in _VALID_PEER_CHALLENGES or not 0.5 < pad_threshold <= 1:
            result(False, "MATCHER_UNAVAILABLE")
            return 2
        arguments = arguments[4:]
    reference_set = bool(arguments and arguments[0] == "--reference-set")
    if reference_set:
        arguments = arguments[1:]
    expected_arg_len = (18,) if poses else ((9,) if peer_challenge else (5, 6, 7))
    if len(arguments) not in expected_arg_len:
        result(False, "MATCHER_UNAVAILABLE")
        return 2

    frame_count = len(arguments) - 4
    reference_path = arguments[0]
    live_paths = arguments[1:1 + frame_count]
    detector_path = arguments[1 + frame_count]
    recognizer_path = arguments[2 + frame_count]
    threshold_text = arguments[3 + frame_count]
    try:
        threshold = float(threshold_text)
    except ValueError:
        result(False, "MATCHER_UNAVAILABLE")
        return 2

    if not math.isfinite(threshold) or not 0 < threshold <= 1:
        result(False, "MATCHER_UNAVAILABLE")
        return 2

    if not all(os.path.isfile(path) for path in (reference_path, *live_paths, detector_path, recognizer_path)):
        result(False, "MATCHER_UNAVAILABLE")
        return 2

    try:
        configure_threads()
        if reference_set:
            with open(reference_path, encoding="utf-8") as manifest:
                reference_paths = json.load(manifest)
            if not isinstance(reference_paths, list) or not 1 <= len(reference_paths) <= 3:
                raise RuntimeError("Invalid reference set")
        else:
            reference_paths = [reference_path]

        req = {
            "mode": "attendance" if poses else ("peer_snap" if peer_challenge else "compare"),
            "detector_model": detector_path,
            "recognizer_model": recognizer_path,
            "threshold": threshold,
            "frame_paths": live_paths,
            "reference_paths": reference_paths,
        }
        if poses:
            req["poses"] = poses
            req["pad_model"] = pad_model
            req["pad_threshold"] = pad_threshold
        elif peer_challenge:
            req["challenge"] = peer_challenge
            req["pad_model"] = pad_model
            req["pad_threshold"] = pad_threshold

        payload, exit_code = handle_request(req, MatcherRuntime())
        print(json.dumps(payload))
        return exit_code
    except ValueError as exc:
        result(False, str(exc))
        return 0
    except Exception:
        result(False, "MATCHER_UNAVAILABLE")
        return 2


if __name__ == "__main__":
    sys.exit(main())
