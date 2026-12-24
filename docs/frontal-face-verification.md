# Frontal face registration and verification

## Scope and evidence

The built-in camera paths now use one frontal protocol for registration, sign-in, QR attendance and local Peer Snap. No steps ask students to turn, nod, look up or blink. Existing device checks, teacher attendance, password login, QR admission, GPS checks, user roles, feature flags, rate limits and attendance records remain in place. A separately configured external Peer Snap service keeps its original challenge contract. That provider can still request a gesture.

The comparison used the checkout at `755fb9f9`, including the local landmark changes present at the start of the investigation. The 755 face-related log entries found locally were test events. They could not establish why any particular student failed or how often it happens. The only image evidence used was controlled public test material. No student biometrics were collected for testing.

### Reproduced problems

- Three centered enrollment views failed the old opposite-turn check with `PROFILE_POSE_VARIATION`. A single-upload path also existed which could skip the multi-view check. The new public endpoint requires three samples from a fresh scan.
- Fourteen slightly translated frontal frames failed the old motion check with `LIVE_POSE_MISMATCH`. The previous browser discarded accumulated frames on brief tracking loss and encoded every accepted frame synchronously.
- PHP serialized contiguous frame indices beginning at zero as a JSON list. Python required a map, so the first progressive upload could fail with `MATCHER_UNAVAILABLE`. A cache write failure could also be acknowledged as a successful upload. The browser and server now exchange explicit index maps and acknowledge only stored samples.
- A Blade shorthand block swallowed the QR setup variable and rendered an HTTP 500 in three attendance tests. An explicit block restored the QR page and its guidance module.
- The two static portraits scored 0.9992 and 0.9024 on the single-frame anti-spoof check, both above the existing 0.90 cutoff. An initial obstruction check also missed an artificial strip over both eyes. Inspecting smaller aligned eye regions rejected that fixture. This check covers severe clipping and missing detail only.

## Capture, enrollment and matching

1. The browser loads the local MediaPipe detector while preparing the camera. It checks one visible face, framing, distance, roll, yaw, pitch, brightness, contrast and focus on a throttled schedule. Two suitable candidates compete in each capture window. Only the better candidate is encoded, using the inspected pixels and asynchronous JPEG encoding. Short quality interruptions discard pending candidates. Multiple faces, abrupt displacement or prolonged tracking loss clear the sequence and any upload acknowledgment.
2. Three registration samples stay local until the student chooses to save. The saved-face replacement action is explicit. Login and QR use five samples, with the first two eligible for early analysis. Slow or failed progressive uploads fall back to the full set. The minimum server challenge duration stays at 3.5 seconds. Camera progress represents selected samples. Final success requires a server decision.
3. The server independently decodes each sample. YuNet checks the face count, bounds and five landmarks. The same SFace alignment and luminance normalization apply to registration and verification, using the full aligned face. Exposure, scale-adjusted blur, aligned focus, clipping, pose and face-size checks run before identity matching. The anti-spoof model takes a separate unnormalized face crop followed by its own RGB preprocessing, following the [Open Model Zoo MN3 input specification](https://raw.githubusercontent.com/openvinotoolkit/open_model_zoo/master/models/public/anti-spoof-mn3/README.md).
4. Each frame must pass MN3. Tracking checks reject repeated pixels, large geometry jumps and insufficient evidence of local change after camera motion is removed. Forward and reverse optical flow and a fitted homography measure residual motion on the aligned 112 × 112 grayscale faces. Translated static fixtures produced residuals about 0.05–0.17 pixels. A new conservative check returns uncertain if the maximum tracked 75th-percentile residual is below 0.20 pixels or too few comparisons are trackable. This heuristic was developed on these fixtures. It is **not independently validated**. Sensor noise, compression, reflections, a moving display or a replay of a moving face could fool it. Very still students could be rejected.
5. Enrollment requires pairwise identity consistency across all three samples and stores only the sharpest passing reference and its encrypted cache entry. No averaging is used. Verification compares each sample against the saved references and checks adjacent samples and the frontal anchor. The weakest required comparison controls the decision. Existing multi-view profiles remain readable. Progressive and full requests use the same final checks and server-created descriptors.

### Thresholds and interpretation

No identity or MN3 cutoff was retuned. The measured configuration used the existing 0.363 SFace cosine threshold. Login and self check-in retain the additional 0.025 uncertainty band, accepting only at or above 0.388. Local Peer Snap retains its own configured reference threshold and adjacent consistency rule. A weak frame cannot be rescued by averaging. The existing MN3 policy rejects scores below 0.50 and treats scores below 0.90 but at least 0.50 as uncertain. Model and policy failures deny the attempt.

A slight shift of the first test photo scored 0.9880 against the original. Darker and brighter variants scored 0.9878 and 0.9949. The second portrait scored 0.2155 against the first. These are single-image component diagnostics. They do not estimate genuine-user or impostor distributions. No authorized independent subject set was available. FAR, FRR, ROC, EER, real enrollment success, verification success, attack detection rates, glasses performance and group differences remain unmeasured. Controlled threshold tests exercised 0.362, 0.363, 0.38799 and 0.388 with test doubles. No student-specific thresholds or fallback approvals were introduced.

## Performance

Windows, Python 3.12, OpenCV 5.1.0, one OpenCV thread, local YuNet, SFace and MN3 ONNX files, warm models. The input was a series of 480 × 480 JPEG crops at quality 85. The component benchmark alternates run order, discards warm-up and measures five iterations. Each row includes the indicated processing work only.

| Measured work | Mean | Median |
| --- | ---: | ---: |
| Legacy 14 full per-frame component passes, paired rerun | 933.43 ms | 917.72 ms |
| One frontal component pass | 72.51 ms | 64.11 ms |
| Three frontal component passes | 251.18 ms | 199.45 ms |
| Five frontal component passes | 437.15 ms | 337.75 ms |
| Decode, detection, checks and alignment, one frame | 21.59 ms | 21.08 ms |
| MN3, one frame | 8.27 ms | 8.03 ms |
| Normalization and SFace, one frame | 36.65 ms | 36.81 ms |
| Optical flow, one pair | 1.92 ms | 1.88 ms |

The paired five-frame component run took about 53% less mean time. The earlier baseline 14-pass run measured 1,686.29 ms mean and 1,610.43 ms median, illustrating substantial machine-load variation. SFace was the largest single stage in both runs. The frontal component rows exercise feature extraction even on a photo to measure cost in isolation. They do not produce authentication decisions. Actual negative decisions can terminate before SFace.

| Real model decision on translated stills | Original mean / median | New mean / median |
| --- | ---: | ---: |
| Registration, 3 frames | 183.74 / 180.73 ms, pose rejection | 96.52 / 97.68 ms, uncertain liveness |
| Verification | 119.76 / 102.40 ms, 14 frames, early pose rejection | 161.79 / 164.10 ms, 5 frames, uncertain liveness |
| Verification final request after 2 precomputed frames | unavailable for the broken prefix | 96.75 / 96.90 ms, 3 frames remaining, uncertain liveness |

The original rejection runs used eight iterations. The new runs used five. The full new verification rejection took longer because it actually ran the passive checks. The last row excludes the earlier upload and extraction. No end-to-end speedup for genuine users was measured.

Verification input fell from 413,979 to 147,763 JPEG bytes (64.3% less) before base64 and HTTP overhead. Enrollment used 88,893 bytes. Upload size varies with the camera scene. Early upload can save time when the network responds promptly. A slow request can result in resending the prefix. The warm daemon, per-device detector reuse and encrypted reference cache remain in use when configured. Cold starts, network conditions and GPS can dominate actual elapsed time.

### Reproduction

The offline script takes the directory containing `yunet.onnx`, `sface.onnx` and `anti-spoof-mn3.onnx`, plus local wheel files for scikit-image 0.24.0 and matplotlib 3.9.2. It reads only the bundled `astronaut.png` and `grace_hopper.jpg` portraits. It does not install packages, contact the application or save images.

```text
python tests/python/benchmark_frontal_face.py <model-directory> <scikit-image-wheel> <matplotlib-wheel>
python -m unittest discover -s tests/python -p "test_*matcher*.py"
node --test tests/js/*.test.cjs
php vendor/bin/phpunit --filter "FrontalFaceEnrollmentTest|FaceMatcherOptimizationTest|FaceLoginVerificationTest|FaceEnrollmentManagementDisplayTest|AttendancePrivacyConsentAndFeaturesTest|PeerBiometricAttendanceTest|PeerSnap|CameraAutoLightingTest|LiveAttendanceMonitorTest|StudentQrScanLifecycleSimulationTest|StudentBackendHardeningTest|GpsGeofencingHardeningTest|DeviceBindingTest|RolePermission" --no-progress
npm run build
```

## Verification results

- The production build, 63 targeted PHP tests (894 assertions), 135 Node tests and 21 Python matcher tests from the staged files passed. The working tree also had three pre-existing local matcher tests, which passed. These totals cover different layers. They do not represent attempts by people.
- The actual ONNX models rejected translated stills at enrollment and verification. A separate in-memory Laravel test sent the JPEGs through the actual PHP upload, normalization and Python process, then tested the two-plus-three chunked verification. Both returned `LIVENESS_UNCERTAIN`. Frozen duplicates failed. No image was committed on rejection.
- The models flagged dim and overexposed frames, two faces, covered eyes, small faces, excessive proximity and off-center framing. Severe Gaussian blur produced no detectable face, so the student would receive a framing hint in that case. The tests also check missing data, invalid embeddings, old challenges, low PAD, identity differences, an uncertain match, interruptions, retries and a lost chunk acknowledgment.
- Successful registration, sign-in and attendance commits used controlled matcher responses in the isolated SQLite tests. These establish the application behavior after a decision. There was no successful real-person liveness test. Tests cover encrypted storage and cache reuse, prior enrollments, consent and replacement, restricted roles, challenge replay, teacher monitoring and geofencing.
- Headless Chrome 158 on Windows at 390 × 844 and Edge 159 at 1440 × 900 used the actual rendered registration page, built MediaPipe module and simulated camera. Registration moved from preview to review and submitted exactly three files only on Save. The browser received a controlled denial and did not show success. Chrome at 320 × 640 handled camera denial. At 768 × 1024 cancellation released the stream. No horizontal overflow was detected at these viewport sizes.
- Chrome login and QR used the real capture module with intercepted test endpoints. Each sent indices 0–1 and then 2–4 and displayed the rejection. QR waited for fresh simulated GPS updates. Edge local Peer Snap sent five files and displayed the rejection. Browser timings with intercepted responses are unsuitable for production estimates. A Node test covers stalled progressive uploads. No physical smartphone, native WebView, Safari, Firefox, real network profile, physical print or screen-replay trial was performed.

## Data handling and rollout

- Registration is restricted to active students. A 70-second, single-use challenge binds the student, session, consent state and existing enrollment version. The server checks again inside the transaction. Adult self-consent requires an explicit declaration. Minors are directed to the school's existing recorded guardian consent process. The account schema does not independently establish age. Self-attestation cannot guarantee a minor will never misrepresent age. School oversight remains necessary.
- A successful scan stores one encrypted JPEG in the existing private record and the corresponding encrypted 128-float embedding in the existing cache. The cache binds account, photo metadata and model version. Invalid, expired or legacy cache entries are recomputed from compatible encrypted photos. Only the student and administrators (not auditors) can preview the enrollment. Temporary descriptors are encrypted, challenge-bound and cleared after finalization or expire with the challenge. Reused exact frame bytes are checked via per-account keyed digests for ten minutes. This does not detect every re-encoding or prove camera provenance.
- Browser capture buffers and tracks are released at completion, interruption or cancellation. Sensitive camera fields are excluded from session input flashing. No face templates or scores are included in new user responses. Existing production HTTPS, HSTS and external HTTPS verifier requirements remain. Verify TLS termination, private storage, cache access and retention policies in the target environment. Successful QR and Peer Snap attendance may retain one encrypted check-in photo for teacher review. Enrollment withdrawal removes the private face profile and revokes linked enrollment. It does not erase attendance history.
- No schema, model, dimension, attendance-policy or feature-flag migration is required. Ship PHP, the built frontend assets and the Python worker together. Restart long-running matcher processes so they use the new protocol. In-flight old challenges require a fresh scan. The former single-photo registration request is intentionally rejected. Keep a protected database backup and the original encryption key under existing retention policy. To roll back, restore the previous application, assets and worker together and expire transient challenges and cache entries. The prior application can read the same encrypted single-reference format. Never restore withdrawn consent or overwrite current attendance during a rollback.
- Before expanding use, run a supervised pilot with approved subjects on low-, mid- and high-range phones, glasses, realistic lighting and different networks. Include genuine attempts, different people, print and screen attacks. Use separate subjects for development and independent final evaluation. Record aggregate failure reasons, quality rejection, enrollment completion, latency percentiles, genuine and impostor score distributions, false acceptance, false rejection and presentation-attack errors by condition and authorized group. Validate the new temporal gate independently. Keep device authentication and teacher-recorded attendance available throughout. No production accuracy or spoof-resistance claim follows from this fixture study.
