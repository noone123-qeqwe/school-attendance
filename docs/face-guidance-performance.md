# Device-adaptive face guidance

## Architecture

The browser and Android WebView use MediaPipe for on-device camera guidance. They capture a fixed sequence of samples and send them to the Laravel verification endpoints. The server uses OpenCV YuNet for detection, SFace for embeddings and cosine comparison, and the configured MiniFASNet/MN3 model for presentation-attack checks in the frontal workflow. The server owns the final decision. The existing worker can reuse loaded models and the application can reuse encrypted, versioned reference embeddings.

The adaptive code changes camera guidance scheduling only. Capture count, sample windows, image size, server preprocessing, models, thresholds, liveness checks, and stored registrations remain unchanged. It adds no uploads or telemetry.

## Configuration and rollout

Adaptive guidance is disabled by default. After the validation below, build the frontend with `VITE_FACE_GUIDANCE_ADAPTIVE=true` in the build environment. Rebuild and deploy the resulting assets using the normal release process. Without this setting the original 125 ms guidance cadence remains in effect.

The lightweight profile uses a 240 ms search interval for constrained or slow devices. Balanced uses 165 ms and high uses 125 ms. Sample selection retains the existing 125 ms cadence, and the original between-sample scheduling remains in place. The profile uses measured analysis time and optional browser capability hints. Unknown core counts use balanced behavior unless measured cost calls for lightweight mode. No device names determine the profile.

On a high profile, a clear frame between samples can trigger a local GPU guidance probe. The probe requires WebGL 2 with a reported non-software renderer, comparable CPU and GPU detections, a measured speed improvement, and reasonable startup cost. It falls back to CPU on errors, poor performance or missing support. The GPU delegate is closed after capture. The server still performs the same checks. Android NNAPI is not used by this WebView/server architecture.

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

Run `python tests/python/benchmark_face_stages.py <model-directory>` with OpenCV and NumPy installed. The benchmark generates non-biometric inputs and does not read application records. Model reload timing measures repeated in-process loading, not a cold operating-system disk cache.

Desktop browser checks used generated patterns and a mocked capture detector. The adaptive build captured three samples in 3.75 seconds. Separate MediaPipe checks on a generated pattern took 402 ms for CPU initialization and 142 ms for the first inference, compared with 128 ms and 201 ms for GPU. The next three inferences took 11–15 ms on CPU and 10–11 ms on GPU. This does not measure real-face accuracy, camera startup, end-to-end latency or battery usage. GPU timing varies substantially with the renderer and its first invocation.

## Validation and limitations

Run `node --test tests/js/face-guidance-performance.test.mjs`, `python -m unittest discover -s tests/python -p test_face_matcher_optimizations.py`, `php artisan test --filter "FaceLoginVerificationTest|FrontalFaceEnrollmentTest|FaceMatcherOptimizationTest|FaceEnrollmentManagementDisplayTest"`, and `npm run build`.

The software tests cover profile selection, GPU selection and fallback, cancellation, existing login and enrollment behavior, cache handling and server security rules. Android `assembleDebug check` passed, including lint and unit tests. Physical Android camera capture, battery and thermal impact, different camera qualities, full recognition accuracy and liveness across device profiles remain unverified. The connected Android browser test could not be opened under the available execution policy. No production biometric records were read or modified for these measurements.

Before enabling the flag, validate authorized test accounts and controlled genuine, different-person and presentation-attack fixtures on representative Android devices. Check permission denial, low light, repeated attempts, model failure, CPU fallback, timing and battery behavior. Record cold and warm end-to-end median and p95, failures and crashes. Confirm the existing registrations and decision boundaries remain valid. Keep all production thresholds unchanged.

## Rollback

Remove `VITE_FACE_GUIDANCE_ADAPTIVE` from the build environment and rebuild the frontend to restore the original guidance behavior. If needed, revert the isolated adaptive-guidance commit. Neither action requires a biometric data migration.
