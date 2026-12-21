# Live face capture and validation

## Capture behavior

Login, QR attendance, frontal Peer Snap and enrollment share the same camera, quality and pose checks. Peer Snap's external gesture provider retains its own challenge protocol.

- `public/js/face-camera-capture.js` requests a front camera at 1280 × 720 and 30 fps with a compatible 24 fps preference on retry. Actual track settings depend on the device. Continuous focus, exposure and white balance are requested only where supported.
- `resources/js/face-capture-quality.js` reads intrinsic video dimensions. The previous square request capped each side at 960 and the previous preview crop could lose faces outside the CSS viewport. Analysis now retains the full frame. Only the display is mirrored. Both portrait and landscape must provide at least 640 × 480 in the appropriate orientation, with a 1280 px processing limit on the longer side. There is no upscaling.
- `resources/js/attendance-face-guidance.js` checks distinct video times, preserves the exact winning pixels and tries JPEG quality 92, 86, 80 and 74 in order until the frame fits the existing transport limit. Repeated JPEGs do not count. Lost tracking, camera rotation and multiple faces invalidate partial sequences.
- `resources/js/face-capture-controls.js` and `public/css/face-sample-controls.css` add quality indicators and manual capture. Both modes require the same checks. Auto capture waits for stability, then counts down for a second. Manual capture starts a validated sequence on tap. Every selected sample passes the detailed landmark check.
- `public/js/camera-face-enrollment.js` keeps three local samples for the existing review and explicit save. `resources/views/auth/login.blade.php`, `public/js/qr-verify.js` and `resources/views/mobile/peer-snap.blade.php` show a preview of the first of five selected frames. Camera tracks are disabled during review. Confirmation releases the frames for submission, including any chunk uploads. Retaking discards the pending set and keeps the original challenge expiry. Cancellation, backgrounding or expiry ends the attempt.

## Quality and security boundaries

Tune browser quality defaults in `captureQuality`. The previous detector accepted candidates after two observations. The current window requires at least eight good observations among the last ten spanning 500 ms or more, with a good current frame. A center jump or size change restarts stability. Quality scores rank eligible samples only.

| Signal | Browser guidance |
| --- | --- |
| Face confidence | BlazeFace ≥ 0.85 for capture, ≥ 0.70 to notice other people |
| Framing | Face width 25–70%, height 30–89%, centered within 17% horizontally and 20% vertically |
| Pose | Yaw and pitch within 15°, roll within 10°, plus the original eye and nose geometry checks |
| Lighting | Face-region mean 70–190, fewer than 2% of samples at each extreme (≤ 8 or ≥ 247), standard deviation ≥ 14 |
| Detail | Sampled, scale-adjusted Laplacian variance ≥ 24. The worker also checks denoised aligned detail and landmark regions. |

BlazeFace scored the initial controlled drawing at 0.894. This motivated keeping a distinct guidance cutoff from YuNet's 0.90. A second local MediaPipe model checks brows, eyes, nose, mouth and jaw geometry and estimates rotation. These are provisional quality settings, not population-calibrated biometric thresholds.

`scripts/match_profile_face.py` still uses YuNet, BGR landmark alignment to 112 × 112 and the same LAB normalization for SFace on enrollment and verification. MN3 receives a separate RGB crop. The worker validates 128 finite nonzero descriptor values, including float32 norm overflow. `FaceReferenceEmbeddingCache.php` rejects incompatible stored values. The server checks all enrollment pairs before selecting the sharpest approved reference. The selected image remains encrypted, with cached embeddings bound to the account and model version.

The default cosine threshold remains 0.363. Login and attendance keep the 0.025 uncertainty margin and the weakest comparison rule. Peer Snap retains its separate policy. The default MN3 cutoff remains 0.90. A controlled shifted still with varying exposure produced apparent optical flow above 0.20 px. A qualifying pair must now clear the same 0.20 px check both before and after compensating for global exposure. Exposure correction cannot promote a failed pair or alter the pixels used for PAD or recognition. Missing tracking data is inconclusive. These checks do not establish resistance to all video replays.

## Deployment and diagnostics

The existing Docker build and Linux CI fetch the [versioned MediaPipe face landmarker](https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task) next to BlazeFace and the MediaPipe WASM files in `public/face-guidance/v1/`. For local development use the same assets and verify the task SHA-256 `64184e229b263107bc2b804c6625db1341ff2bb731874b0bcc2fe6544e0bc9ff`. The PWA caches versioned files after a successful request. Missing model files stop capture and prompt a retry.

- With `FACE_MATCH_DIAGNOSTICS=true`, `FaceCameraCapture.diagnostics()` reports the latest startup status and available track dimensions and frame rate. `php artisan face:performance attendance` and `php artisan face:performance enroll_frontal` show bounded timings and approved outcome counts. Use `--stage=embedding`, `--stage=liveness` or `--stage=matching` for stage timings. See `FaceMatcherProcess.php` and `FacePerformanceMetrics.php`.
- With `VITE_FACE_GUIDANCE_DIAGNOSTICS=true` at build time, use the guidance module's `getFaceCaptureDiagnostics()` for the most recent quality readings, `getFaceGuidanceDiagnostics()` for timing and completion totals, and `getFaceVerificationDiagnostics()` for login and attendance outcomes. The reading counts refer to analyzed frames and include retakes. Capture elapsed time includes time spent reviewing. Raw frames, landmark arrays, passwords, account IDs and embeddings are excluded from diagnostics.

## Controlled validation

One run on a Windows development host used headless Chrome, an isolated canvas stream and the actual local models. The five comparable continuous profiles use the same synthetic drawing. All five completed before and after. After the changes the browser reported one face in 110 of 110 analyzed frames across those profiles. This is a fixture check only.

| Capture scenario | Before (ms) | After (ms) |
| --- | ---: | ---: |
| Standard desktop | 3,784 | 3,702 |
| Simulated lower-resource profile | 3,776 | 3,730 |
| Simulated higher-resource profile | 3,769 | 3,785 |
| CPU throttled 4× | 4,103 | 5,462 |
| Simulated thermal pressure | 3,782 | 3,848 |
| Mean, five continuous profiles | 3,842.8 | 4,105.4 |
| Tracking loss and reacquisition | 6,993 | 8,722 |

The stability window and extra landmark checks cost time under CPU pressure and after reacquisition. Additional scenarios completed three-sample enrollment capture in 3,704 ms and portrait manual capture in 4,091 ms. A landscape capture, retake, second capture and confirmation took 8,898 ms. The browser test checks that no prefix is sent on retake and that canceling during review or scanning releases the UI. It uses a simulated confirmation click. No account is enrolled in this test.

Five-run, one-thread OpenCV means on two public picture fixtures from local test wheels follow. The time differences include host variability. The still-image rejection timings do not include a successful sign-in.

| Operation | Before (ms) | After (ms) |
| --- | ---: | ---: |
| Detect and align | 23.45 | 20.14 |
| Embedding | 39.67 | 34.05 |
| Static enrollment rejection | 108.30 | 87.81 |
| Static full verification rejection | 175.66 | 148.86 |
| Static final request with cached prefix | 109.53 | 90.46 |

The two same-source crop comparisons scored 0.9845 and 0.9767. Cross-source comparisons scored 0.1856 and 0.2187. The scores were unchanged. The shifted photograph with exposure variation cleared the previous motion gate. All six standard and exposure-varied static controls now returned `LIVENESS_UNCERTAIN` across registration, full verification and the cached-prefix path. Dim, clipped, blurred, obstructed, too-small, too-close, off-center and two-person controls were rejected. A generated JPEG at VGA, HD and portrait HD yielded compatible profile, live and cached embeddings.

## Reproduce and calibrate

1. Prepare the pinned browser and worker assets from the Dockerfile. Use `node tests/browser/face-guidance-smoke.mjs` with `CHROME_PATH` and `FACE_TEST_PYTHON` set as needed. The test uses 30 fps synthetic video, not measured physical camera throughput.
2. Set `FACE_TEST_MODEL_DIR` to the local model directory and run `python -m unittest discover -s tests/python`. The daemon integration case requires Unix sockets. Run `python tests/python/benchmark_frontal_face.py MODELS SKIMAGE_WHEEL MATPLOTLIB_WHEEL --runs 5` with the public fixtures in scikit-image 0.24.0 and Matplotlib 3.9.2.
3. For approved labeled captures use `python tests/python/validate_face_profiles.py MANIFEST --models MODELS --threshold 0.363 --pad-threshold 0.90` with the actual deployed values. Keep subjects and sessions for final evaluation separate from tuning. Include multiple cameras, glasses, expressions, lighting, presentation attacks and realistic network conditions. Measure time to first acceptable capture separately from review and submission latency.
4. The evaluator reports counts and denominators per thread setting. Identity false rejection and false acceptance use completed identity decisions after liveness. End-to-end genuine success also includes earlier failures. The liveness table counts uncertain decisions as rejections and lists unavailable or quality-only results separately. Empty denominators produce null. Reject any candidate change that increases unauthorized acceptances or weakens a liveness check.

No consenting live sessions or approved population dataset were used. Genuine success, FAR, FRR, real camera detection rate and liveness accuracy remain unmeasured. No security threshold was recalibrated from these fixtures.
