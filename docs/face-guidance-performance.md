# Device-adaptive face guidance

## Architecture

The browser and Android WebView use MediaPipe for on-device camera guidance. They capture a fixed sequence of samples and send them to the Laravel verification endpoints. The server uses OpenCV YuNet for detection, SFace for embeddings and cosine comparison, and the configured MiniFASNet/MN3 model for presentation-attack checks in the frontal workflow. The server owns the final decision. The existing worker can reuse loaded models and the application can reuse encrypted, versioned reference embeddings.

The adaptive code changes camera guidance scheduling only. Capture count, sample windows, image size, server preprocessing, models, thresholds, liveness checks, and stored registrations remain unchanged. It adds no uploads or telemetry.

## Configuration and rollout

Adaptive guidance is disabled by default. After the validation below, build the frontend with `VITE_FACE_GUIDANCE_ADAPTIVE=true` in the build environment. Rebuild and deploy the resulting assets using the normal release process. Without this setting the original 125 ms guidance cadence remains in effect.

The lightweight profile uses a 240 ms search interval for constrained or slow devices. Balanced uses 165 ms and high uses 125 ms. Sample selection retains the 125 ms cadence. Between usable samples, the maximum check interval is 500 ms for lightweight, 350 ms for balanced and 280 ms for high. Failed quality checks retain the original reacquisition cadence. The profile uses measured analysis time and optional browser capability hints. Unknown core counts use balanced behavior unless measured cost calls for lightweight mode. No device names determine the profile.

The Android wrapper also reports low-RAM and memory-pressure states and, on Android 10 or newer, thermal status. Guidance checks these signals and the active camera frame rate at most once every two seconds. Severe thermal pressure, low memory or a camera rate at or below 15 fps selects lightweight guidance. Moderate thermal pressure prevents GPU selection. Older wrappers and browsers fall back to available hints. These signals never change capture counts, image processing or server decisions.

On a high profile, a clear frame immediately after a sample can trigger a local GPU guidance probe. The probe requires WebGL 2 with a reported non-software renderer, comparable CPU and GPU detections, a measured speed improvement, and reasonable startup cost. Initialization has a 750 ms asynchronous timeout and late delegates are closed. Synchronous browser or driver calls can still block the page. It falls back to CPU on errors, poor performance or missing support. The GPU delegate is closed after capture. The server still performs the same checks. Android NNAPI is not used by this WebView/server architecture.

The optional server setting `FACE_MATCH_THREADS=adaptive` enables calibration in the serial Unix-socket worker. It tests one and two OpenCV threads using generated arrays, bounds the choice by CPU quota and affinity, and selects two only when outputs are bit-identical and median latency improves by at least 15% without a substantial tail regression. It restores the detector input size afterward. Failed calibration and one-shot processes use one thread. The default remains `1`. Set the variable in the server process environment to configure the worker.

For local capture diagnostics, build with `VITE_FACE_GUIDANCE_DIAGNOSTICS=true`. The guidance module exports `getFaceGuidanceDiagnostics()` and `clearFaceGuidanceDiagnostics()`. Import the same built guidance module used by the page to inspect the in-memory summary. It reports median and p95 camera-open, capture, combined analysis and encoding times, plus completed and attempted capture counts. It also counts analyses by profile and GPU selection, rejection, unavailability and fallback events. The most recent 50 attempts are retained in memory. Camera permission failures before capture, network verification time, battery and crashes are outside this summary. No frames, identifiers, scores or telemetry are sent. The flag is off by default.

The same build flag enables local end-to-end login and attendance timings through `getFaceVerificationDiagnostics()` and `clearFaceVerificationDiagnostics()`. Results include median, p95 and outcome counts for the first observed and subsequent attempts in each flow. The first observed attempt is not necessarily a cold process start. Timings include the options request, camera, capture and final server response. Attendance also includes location and any required device prompt. Attempts that fail before the guidance module loads are absent. A maximum of 50 completed observations is retained in memory per page. No identifiers, images or scores are recorded. Browser crashes cannot reliably be counted by this mechanism.

For optional server-side matcher round-trip timings, set `FACE_MATCH_DIAGNOSTICS=true` with a shared Laravel cache supporting locks. Run `php artisan face:performance attendance` to read the latest 256 samples for that operation. Other supported operations are `peer_snap`, `compare`, `enroll_frontal`, `validate_profile` and `extract_samples`. The report contains median, p95 and unavailable counts. Cache contention or errors can drop samples. The cache stores timing and availability only, with a one-day expiry. Timings exclude the surrounding HTTP request, client capture, and the metrics write itself. Disable the flag to stop recording.

Use `php artisan face:performance attendance --stage=detection` for stage timings. Supported stages are `detection`, `quality`, `liveness`, `embedding` and `matching`. Times are exclusive of nested stages and summed across the request. A stage absent from a failed or early-exit request has no sample. Stage timings are returned only to the local PHP worker caller and removed before the matcher result is used. They contain no images, scores or identifiers.

For an authorized connected Android device, the read-only PowerShell sampler can record system resource conditions during a test. Supply the device serial from `adb devices`.

```powershell
& .\tests\android\Measure-FaceDeviceBaseline.ps1 -Serial <device-serial> -Samples 12 -IntervalSeconds 5 -IncludeAppProcess
```

The optional app measurements cover the Smart Classroom Attendance process when Android exposes it. A null value means the measurement was unavailable or the process was absent. CPU busy and battery readings cover the whole device. The sampler does not launch the app, change device settings, access app data or collect biometric material. Run matched idle and verification sessions under comparable conditions to assess resource impact. Battery charge counters can be coarse or unavailable, and sampling itself adds overhead. These readings alone cannot attribute battery consumption to verification.

## Baseline and repeat measurements

Windows CPU, OpenCV 5.1, one OpenCV thread, synthetic arrays, 30 warm runs per stage and seven model reloads. Values are median / p95 in milliseconds. The second run used the same server implementation. Differences reflect run variation and do not establish a server speedup.

| Stage | Before | After |
| --- | ---: | ---: |
| Model reload | 228.59 / 235.29 | 232.42 / 262.72 |
| YuNet at 640 px | 32.48 / 36.02 | 32.53 / 35.08 |
| Quality proxy | 0.09 / 0.13 | 0.09 / 0.22 |
| PAD | 7.76 / 10.39 | 7.80 / 8.94 |
| SFace and normalization | 34.00 / 48.77 | 34.07 / 35.21 |
| Vector comparison | <0.01 / <0.01 | <0.01 / 0.01 |
| Synthetic stage total | 77.13 / 91.88 | 75.56 / 88.53 |

The total used 15 runs. The measured process working set was approximately 38 MiB initially, 96–97 MiB with models loaded, and 195 MiB after inference. The after-run synthetic total consumed 1,156 ms of process CPU time over 15 runs. Model loading and embedding generation were the largest measured costs.

On the same Windows machine, the new CPU calibration selected two threads. In a separate run, the synthetic stage total changed from 101.60 / 142.42 ms to 74.70 / 85.90 ms after calibration. Process CPU time for ten runs rose from 1,062.5 to 1,343.8 ms. These measurements do not predict production throughput. A separate alternating test found bit-identical SFace outputs and PAD scores on generated inputs at one, two and four threads. No faces were detected in the synthetic detector inputs. Calibration adds work on the first eligible request after model loading.

Run `python tests/python/benchmark_face_stages.py <model-directory> --calibrate` with OpenCV and NumPy installed. The benchmark generates non-biometric inputs and does not read application records. Model reload timing measures repeated in-process loading, not a cold operating-system disk cache.

Add `--drawn-face` to measure the actual detector, quality and alignment, PAD, embedding and comparison on a deterministic fictional drawing. CI publishes these measurements with its benchmark artifact. The drawing exercises model execution and rejection checks, and cannot establish live recognition accuracy. The one-frame aggregate times isolated stages even when PAD rejects the drawing. It does not represent a successful authentication.

On Windows with OpenCV 4.10 and NumPy 1.26, 12 runs on the drawing measured detection at 42.63 / 44.50 ms, frame quality and alignment at 54.59 / 65.40 ms, PAD at 10.27 / 11.00 ms, and embedding at 32.26 / 36.87 ms. The one-frame aggregate measured 93.97 / 113.60 ms. The CPU calibration kept one thread because the measured gain was below its threshold. The real PAD model rejected the drawing. These values are median / p95 and include no camera or network time.

The Linux CI job publishes a `face-benchmark-linux` artifact. In run 50439648317, OpenCV 4.10 synthetic stage totals were 33.77 / 36.27 ms before calibration and 20.69 / 21.01 ms after selection of two threads. Each total used six runs. CPU time rose from 205.0 to 235.4 ms. Model loading was 68.03 / 99.96 ms and the final process resident set was 242.5 MiB. These are hosted-runner measurements and do not establish Android camera or end-to-end performance.

Desktop browser checks used generated patterns and a mocked capture detector. The adaptive build captured three samples in 3.75 seconds. Separate MediaPipe checks on a generated pattern took 402 ms for CPU initialization and 142 ms for the first inference, compared with 128 ms and 201 ms for GPU. The next three inferences took 11–15 ms on CPU and 10–11 ms on GPU. This does not measure real-face accuracy, camera startup, end-to-end latency or battery usage. GPU timing varies substantially with the renderer and its first invocation.

## Validation and limitations

Run `node --test tests/js/face-guidance-performance.test.mjs`, `python -m unittest discover -s tests/python -p "test_*.py"`, `php artisan test --filter "FaceLoginVerificationTest|FrontalFaceEnrollmentTest|FaceMatcherOptimizationTest|FaceEnrollmentManagementDisplayTest"`, and `npm run build`.

The software tests cover profile selection, GPU and CPU selection and fallback, cancellation, existing login and enrollment behavior, cache handling and server security rules. Android `assembleDebug check` passed, including lint and unit tests. The Linux CI face-worker job exercises the Unix socket protocol with the pinned models and synthetic inputs. Windows Python lacks Unix socket support, so that integration test is skipped locally. Physical Android camera capture, battery and thermal impact, different camera qualities, full recognition accuracy and liveness across device profiles remain unverified. The connected Android browser test could not be opened under the available execution policy. No production biometric records were read or modified for these measurements.

Run `node tests/browser/face-guidance-smoke.mjs` with Chrome or Edge, Node 22 or newer, and Python with OpenCV and NumPy. First prepare `public/face-guidance/v1` using the asset steps in Dockerfile or the CI workflow. Set `CHROME_PATH` and `FACE_TEST_PYTHON` when needed. The test builds both guidance variants in memory, feeds a generated drawing through a local canvas video stream, and runs the real MediaPipe detector and capture code. It checks the baseline, constrained and high-capability browser hints, and cancellation with no face. Desktop software rendering does not verify Android hardware acceleration, real camera permission handling, liveness or authentication. The CI job sets `FACE_CHROME_NO_SANDBOX=true` for its isolated runner only. Chrome uses a temporary profile in the OS temporary directory.

One Windows Chrome run recorded 18 analyses for the baseline and 14 for constrained hints while capturing five samples in approximately 3.8 seconds in both cases. This is a single generated-stream observation and does not measure battery savings. The browser test also removes the face after two samples and checks that the streamed sequence resets before reacquisition completes. It exercises Chrome's 4× CPU throttling and a simulated native thermal change from normal to severe. One throttled run captured five samples in 4.01 seconds. The thermal simulation observed the updated status on its second capability read and completed capture in 3.78 seconds.

Before enabling the flag, validate authorized test accounts and controlled genuine, different-person and presentation-attack fixtures on representative Android devices. Check permission denial, low light, repeated attempts, model failure, CPU fallback, timing and battery behavior. Record cold and warm end-to-end median and p95, failures and crashes. Confirm the existing registrations and decision boundaries remain valid. Keep all production thresholds unchanged.

For local server-side checks, `tests/python/validate_face_profiles.py` runs approved, held-out frontal sequences through the production matcher with one and two OpenCV threads. It requires genuine, impostor and spoof cases and reports aggregate outcomes, decision differences and latency. Failed detection or an unavailable model does not count as a successful spoof rejection. It does not evaluate the camera, browser delegate, or physical liveness.

Keep the manifest and images outside the repository. Each JSON entry contains a `label` of `genuine`, `impostor`, or `spoof`, a `references` array of one to three image paths, and a `frames` array of five captured frame paths. Also supply opaque `reference_subject`, `probe_subject`, `reference_session` and `probe_session` labels. Genuine subjects must match and impostor subjects must differ. Reference and probe sessions must differ. Live frames must have distinct contents and differ from the references. Static replay fixtures may repeat a frame for `spoof`. Duplicate cases are rejected. Paths can be relative to the manifest. Use approved test subjects and presentation-attack fixtures only. Run the command with the exact deployed thresholds.

Subject and session labels are supplied by the test operator and are not independently verified. The validator rejects conflicting labels for the same live image across cases. Content hashes catch byte-identical files, including copies under different names, and cannot detect re-encoded copies. Review provenance, consent, independence and coverage before using the report. Labels and hashes are not included in the output.

```text
python tests/python/validate_face_profiles.py <manifest.json> --models <model-directory> --threshold <deployed-match-threshold> --pad-threshold <deployed-pad-threshold>
```

The command exits unsuccessfully for missing categories, unexpected decisions or differences between the two thread configurations. Review sample coverage and false accepts and rejects separately before approving a rollout. The tool does not access the application database or save embeddings.

## Rollback

Remove `VITE_FACE_GUIDANCE_ADAPTIVE` from the build environment and rebuild the frontend. Set `FACE_MATCH_THREADS=1` and restart the worker to restore single-thread server execution. Neither action requires a biometric data migration.
