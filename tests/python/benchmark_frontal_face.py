"""Offline timings and negative controls, never an authentication path or an accuracy study.

Supply local wheel archives. Only the two named public test pictures are read.
No camera, student records, saved templates or network access are used.
"""
import argparse
import base64
from pathlib import Path
import statistics
import sys
import time
from zipfile import ZipFile

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
import match_profile_face as m


def burst(archive, name, center, side):
    with ZipFile(archive) as z:
        data = z.read(next(path for path in z.namelist() if path.endswith("/" + name)))
    image = m.cv2.imdecode(m.np.frombuffer(data, m.np.uint8), 1)
    x, y = center
    result = []
    for i in range(14):
        left, top = x - side // 2 + i % 5, y - side // 2 + i % 3
        result.append(m.cv2.resize(image[top:top+side, left:left+side], (480, 480)))
    return result


def jpeg(image):
    return m.cv2.imencode(".jpg", image, [m.cv2.IMWRITE_JPEG_QUALITY, 85])[1].tobytes()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("models", type=Path)
    parser.add_argument("skimage_wheel", type=Path)
    parser.add_argument("matplotlib_wheel", type=Path)
    parser.add_argument("--runs", type=int, default=5)
    args = parser.parse_args()
    m.configure_threads()
    rt = m.MatcherRuntime()
    detector, sface, mn3 = [str(args.models / (name + ".onnx")) for name in ("yunet", "sface", "anti-spoof-mn3")]
    cfg = dict(detector_model=detector, recognizer_model=sface, pad_model=mn3, threshold=.363, pad_threshold=.90)
    det, state = rt.detector(detector)
    rec, pad = rt.recognizer(sface), rt.pad(mn3)
    images = burst(args.skimage_wheel, "astronaut.png", (223, 120), 222)
    other_images = burst(args.matplotlib_wheel, "grace_hopper.jpg", (268, 227), 425)
    other = other_images[0]
    raw = list(map(jpeg, images))
    frames = [base64.b64encode(data).decode("ascii") for data in raw]
    reference = m.face_feature(raw[0], det, rec, "PROFILE", size_state=state)[0]
    # Check reference selection in both directions, independently of liveness.
    # Crops of a still photo are never evidence of successful authentication.
    other_ref = m.face_feature(jpeg(other), det, rec, "PROFILE", size_state=state)[0]
    for i, photos in enumerate((images, other_images), 1):
        probe = m.face_feature(jpeg(photos[3]), det, rec, "PROFILE", size_state=state)[0]
        for j, enrolled in enumerate((reference, other_ref), 1):
            score = m.best_reference_score([enrolled], probe, rec)
            print("probe", i, "reference", j, "cosine", round(score, 4))
            if (score >= cfg["threshold"]) != (i == j):
                raise RuntimeError("Unexpected fixture pair result")

    enrollment = dict(cfg, mode="enroll_frontal", frames_b64=frames[:3])
    verify = dict(cfg, mode="attendance", poses=["front"] * 5, frames_b64=frames[:5],
                  reference_embeddings=[m.encode_embedding(reference)])
    chunk, _ = m.handle_request(dict(cfg, mode="extract_samples", poses=verify["poses"],
                                     frames_by_index={"0": frames[0], "1": frames[1]}), rt)
    if not chunk.get("ok"):
        raise RuntimeError("Fixture failed early quality checks")
    final = dict(verify, frames_by_index={str(i): frames[i] for i in range(2, 5)},
                 precomputed_samples=chunk["samples"])
    del final["frames_b64"]

    # A second negative control changes overall exposure between shifted views
    # of a single photograph. It must never be counted as live movement.
    exposure = [base64.b64encode(jpeg(m.cv2.convertScaleAbs(photo, alpha=gain, beta=offset))).decode("ascii")
                for photo, gain, offset in zip(images, [1., .98, 1.02, .96, 1.04], [0, 6, -6, 9, -9])]
    prefix, _ = m.handle_request(dict(cfg, mode="extract_samples", poses=verify["poses"],
                                      frames_by_index={"0": exposure[0], "1": exposure[1]}), rt)
    if not prefix.get("ok"):
        raise RuntimeError("Exposure control failed before the motion check")
    exposure_final = dict(final, frames_by_index={str(i): exposure[i] for i in range(2, 5)},
                          precomputed_samples=prefix["samples"])
    for label, request in [("enroll", enrollment), ("verify", verify), ("chunked", final),
                           ("exposure_enroll", dict(enrollment, frames_b64=exposure[:3])),
                           ("exposure_verify", dict(verify, frames_b64=exposure)),
                           ("exposure_chunked", exposure_final)]:
        out, status = m.handle_request(request, rt)
        print(label, out["code"])
        if status or out["code"] not in ("LIVENESS_FAILED", "LIVENESS_UNCERTAIN", "LIVENESS_MOTION_INSUFFICIENT"):
            raise RuntimeError("Unexpected result on static negative control")

    first = images[0]
    for name, image in [
        ("shifted", images[1]), ("other", other), ("darker", m.cv2.convertScaleAbs(first, alpha=.8)),
        ("brighter", m.cv2.convertScaleAbs(first, beta=22)), ("dim", first // 5),
        ("overexposed", m.cv2.convertScaleAbs(first, beta=105)), ("blur", m.cv2.GaussianBlur(first, (33, 33), 8)),
        ("two", m.np.concatenate([first, other], axis=1)),
        ("covered", m.cv2.rectangle(first.copy(), (120, 180), (340, 240), (0, 0, 0), -1)),
        ("small", m.cv2.copyMakeBorder(first, 255, 255, 255, 255, 0)), ("close", first[112:368, 112:368]),
        ("off_center", m.cv2.copyMakeBorder(first, 0, 0, 400, 0, 0)),
    ]:
        try:
            sample = m._frontal_frame(jpeg(image), det, rec, state)
            feature = m._checked_feature(rec, sample[3])
            print(name, "cosine", round(m.best_reference_score([reference], feature, rec), 4),
                  "PAD", round(m._score_pad_crop(sample[2], pad), 4))
        except ValueError as exc:
            print(name, str(exc))

    # Isolated component cost, including recognition even for static images.
    # No decision is returned or stored by these component measurements.
    first_sample, second_sample = [m._frontal_frame(data, det, rec, state) for data in raw[:2]]

    def components(n):
        samples = [m._frontal_frame(data, det, rec, state) for data in raw[:n]]
        for i, sample in enumerate(samples):
            m._score_pad_crop(sample[2], pad)
            if i:
                m._local_motion(samples[0][4], sample[4])
            m.best_reference_score([reference], m._checked_feature(rec, sample[3]), rec)

    print("JPEG bytes", {n: sum(map(len, raw[:n])) for n in [1, 3, 5, 14]})
    tasks = {
        "static_enroll": lambda: m.handle_request(enrollment, rt),
        "static_verify": lambda: m.handle_request(verify, rt),
        "static_final": lambda: m.handle_request(final, rt),
        "detect_align": lambda: m._frontal_frame(raw[0], det, rec, state),
        "pad": lambda: m._score_pad_crop(first_sample[2], pad),
        "feature": lambda: m._checked_feature(rec, first_sample[3]),
        "motion_pair": lambda: m._local_motion(first_sample[4], second_sample[4]),
        "legacy_14_components": lambda: [m.attendance_sample(data, det, rec, pad) for data in raw],
    }
    for n in [1, 3, 5]:
        tasks[f"frontal_{n}_components"] = lambda count=n: components(count)
    timings = {label: [] for label in tasks}
    for i in range(args.runs + 1):
        for label in (reversed(tasks) if i % 2 else tasks):
            start = time.perf_counter()
            tasks[label]()
            if i:
                timings[label].append(1000 * (time.perf_counter() - start))
    for name, times in timings.items():
        print(name, "ms mean/median", round(statistics.mean(times), 2), round(statistics.median(times), 2))


if __name__ == "__main__":
    main()
