# Comprehensive Face Registration & Face Verification Architecture

## 1. Root Cause Audit (Part 1 — Existing Face Registration Failure)

### Observed Reproduction Sequence (from Screen Recording `00:00`–`00:05`)
1. User captures frontal face samples and reaches **Review your scan** (`00:00`–`00:01`) displaying *"One of three samples. Save to run the checks and keep your clearest verified photo."*
2. User taps **Register face** (`00:02`–`00:03`); screen transitions to **Checking your scan** with *"Checking quality, liveness and consistency..."*.
3. Verification fails after ~2 seconds (`00:04`–`00:05`), returning to Step 1 (**Scan**) with **`Camera off`**, account status **`Not Enrolled`**, and the error:
   > `Liveness could not be verified. Use the live camera, device verification, or ask your teacher for help.`

### Exact Technical Root Causes Found in Codebase

1. **Architectural Conflation: Static Review Photographs Treated as Proof of Liveness**
   - `public/js/camera-face-enrollment.js` (lines 193–239) captures 3 still JPEG blobs while instructing the user to **"Hold still"** (`resources/js/face-capture-quality.js`: `maxFrameStep = 0.024`, `maxDrift = 0.038`), then immediately executes `stopCamera()` (line 228) **before** rendering the Review screen.
   - When the user clicks **Register face** (lines 255–285), **no live camera stream or liveness SDK session is started**. The browser merely uploads those 3 previously captured static JPEGs to `POST /profile/face-enrollment` (`ProfilePhotoController::enrollFace`) and wipes `frames = []` and `canvas.width = 0` prior to receiving server confirmation.

2. **Brittle 2D Single-Frame Passive PAD & Contradictory Motion Heuristics**
   - `ProfileFaceEnrollmentService::validateViews` delegates to `scripts/match_profile_face.py` (`mode = "enroll_frontal"`), which attempts to prove human liveness solely from the 3 static JPEGs using:
     - `anti-spoof-mn3.onnx` (`_score_pad_crop`, threshold `0.90`, hard fail `< 0.50` -> `LIVENESS_FAILED`) evaluated on a tight 128×128 YuNet crop without context margin.
     - Empirically reproduced directly on the screen recording's preview frame (`345×501`, `det_score = 0.941`):
       - Scale `1.00×` tight crop: `PAD_SCORE = 0.8768` (fails `0.90` cutoff!)
       - Scale `1.15×` crop: `PAD_SCORE = 0.9592`
       - Scale `1.30×` crop: `PAD_SCORE = 0.0797` (instant false `LIVENESS_FAILED` on a real person wearing eyeglasses under indoor lighting!)
     - `check_frontal_sequence()` requires aligned 112×112 grayscale L1 difference `>= 0.30` (otherwise `LIVENESS_FAILED`) and non-planar optical-flow residual `>= 0.20px` (otherwise `LIVENESS_UNCERTAIN`), directly contradicting the frontend stability gate that forces the user to freeze completely motionless during capture.

3. **Destructive Camera Lifecycle & State Reset**
   - `camera-face-enrollment.js` stops all `MediaStream` tracks before review, has no active frame-delivery confirmation (`videoWidth`/`videoHeight` + advancing `currentTime`/`requestVideoFrameCallback`), lacks `mute`/`unmute` track health monitoring, and on failure executes `reset()` which wipes all sample state, displays `Camera off`, and obscures the true diagnostic error behind one generic message.

4. **Missing Centralized Go Biometric Orchestration & Professional Liveness SDK**
   - Neither **FaceTec 3D Liveness SDK** nor **Amazon Rekognition Face Liveness** was integrated.
   - No centralized Go backend service existed to decouple liveness provider adapters, session binding, replay prevention, independent liveness vs. matching decisions, encrypted biometric storage, and audit logging.

---

## 2. Explicit Separation of Biometric Stages

This upgraded architecture enforces strict separation across six distinct processes (never treated as interchangeable):

| Stage | Responsibility | Executed By | Never Substituted With |
|---|---|---|---|
| **1. Face Detection** | Locate single human face, bounding box, and landmarks | Client live guidance (MediaPipe) + Provider SDK + Backend verification | Static image dimensions or UI oval alignment alone |
| **2. Face Image Quality Assessment** | Evaluate centering, distance, illumination, contrast, focus/blur, obstruction, single-face constraint | Client pre-capture gate + Backend/Provider quality validator | Passing face detection alone |
| **3. Genuine Human Liveness Detection** | Cryptographically & optically verify physical live human presence (3D depth/motion/active streaming PAD) | Official **FaceTec 3D Liveness SDK** (Primary) or **Amazon Rekognition Face Liveness** (Alternative) | Static review photos, multiple copies of one photo, or frontend booleans |
| **4. Face Matching & Identity Verification** | Compare newly liveness-verified face against stored reference (or enrollment consistency set) using backend thresholds | Provider server-side 3D:3D / 3D:2D (`FaceTec`) or `CompareFaces` (`AWS Rekognition`) / backend embedding comparator | Frontend similarity scores or unverified claims |
| **5. Biometric Enrollment & Registration** | Record informed consent, collect 3 validated quality samples, run genuine live liveness, cross-match live liveness reference to samples, encrypt & persist reference | Centralized Go Biometric Registration Service + Laravel Enrollment Record | Saving static photos before liveness passes |
| **6. Subsequent Face Authentication** | Verify active enrollment exists, issue fresh single-use session, run genuine live liveness + backend face match, issue authenticated session | Centralized Go Face Verification Service + Laravel Auth Controller | Reusing enrollment sessions or separate incompatible matchers |

---

## 3. Provider Evaluation: FaceTec 3D Liveness SDK vs. Amazon Rekognition Face Liveness

| Criterion | **Primary Recommendation: FaceTec 3D Liveness SDK** (`facetec`) | **Alternative Provider: Amazon Rekognition Face Liveness** (`aws_rekognition`) |
|---|---|---|
| **Official Docs** | https://dev.facetec.com/ | https://docs.aws.amazon.com/rekognition/latest/dg/face-liveness.html |
| **Liveness Security** | Real-time 3D FaceScan + 3D FaceMap; iBeta Level 1 & Level 2 PAD certified against print, replay, 2D/3D masks, and deepfake injection | Live streaming video + color/oval challenge via AWS managed ML models; confidence score (0–100) + reference & audit images |
| **Face Matching** | Native 3D:3D re-verification (`/match-3d-3d`) & 3D:2D (`/match-3d-2d`) using stored 3D FaceMap (`externalDatabaseRefID`) | `CompareFaces` comparing `GetFaceLivenessSessionResults` `ReferenceImage` against encrypted enrolled reference image |
| **Web Support** | Official Browser SDK (WebAssembly + WebRTC `getUserMedia`) | Official AWS Amplify `FaceLivenessDetector` (React/Web streaming) |
| **Mobile (Android / iOS)** | Official Android AAR (`FaceTecSDK`) & iOS XCFramework (`FaceTecSDK.xcframework`); also supports WebView, with native bridge preferred for best camera & anti-injection control | Official Amplify Android & Amplify Swift iOS Liveness SDKs; WebView streaming has compatibility caveats, so native bridge is strongly preferred |
| **Backend Architecture** | Self-hosted **FaceTec Server Core** (Java/Docker) in private infrastructure; **Go backend** orchestrates auth, sessions, and calls FaceTec REST API (`/session-token`, `/enrollment-3d`, `/match-3d-3d`, `/liveness-3d`) | Managed AWS cloud service; **Go backend** calls Rekognition directly via **AWS SDK for Go v2** (`CreateFaceLivenessSession`, `GetFaceLivenessSessionResults`, `CompareFaces`) |
| **Data Residency & Privacy** | **Full private residency** — FaceTec Server Core runs inside school/private infrastructure; ideal for student biometric privacy (RA 10173 / GDPR) | Region-bound to supported AWS Rekognition Face Liveness regions (e.g., `us-east-1`, `ap-northeast-1`, `eu-west-1`, `ap-south-1`); video streams traverse AWS |
| **Pricing & Licensing** | Quote-based enterprise license / annual or volume commitment; self-hosted server infrastructure cost | Pay-as-you-go utility pricing (~$0.015 per completed liveness check) + minimal `CompareFaces` fee; zero server licensing overhead |
| **When to Select** | Production deployments prioritizing maximum spoof resistance (3D FaceMaps), cross-device consistency, WebView/native parity, and private data residency | Pilot/cost-sensitive deployments without enterprise license budget or Docker/Java server hosting capacity, where AWS region latency & cloud residency are acceptable |

### Selection Rule
- **Exactly ONE provider** is active per deployment via `BIOMETRIC_LIVENESS_PROVIDER` (`facetec` or `aws_rekognition`). The system never runs both overlapping providers for a user.
- **No silent downgrade**: If `facetec` or `aws_rekognition` is configured and its credentials, server, or client SDK are unavailable or unsupported on a device, the system fails closed with structured error codes (`LIVENESS_SESSION_CREATION_FAILED`, `LIVENESS_NETWORK_TIMEOUT`, etc.) and guides the user to retry, use device passkey/fingerprint verification, or request teacher assistance.
- **No hardcoded or assumed credentials**: Both providers ship disabled/unconfigured until real environment secrets are supplied on the server.

---

## 4. Centralized Go Biometric Service Architecture (`services/biometric-go/`)

```
Web / Android / iOS Client
  │  (Official FaceTec SDK or AWS Amplify Liveness SDK + Managed Camera Lifecycle)
  ▼
Laravel Web/API Gateway (/api/biometrics/face/*)
  │  • User Authentication (Session+CSRF or Sanctum Bearer)
  │  • Scoped Biometric Password Reauth Grant (enroll/delete)
  │  • Informed Consent & Minor Guardian Enforcement
  │  • HMAC-SHA256 Signed Internal Requests (X-Biometric-Service-Timestamp / Nonce / Signature)
  ▼
Centralized Go Biometric Backend (services/biometric-go)
  ├── Authentication & Device-Session Binding Service (internal/auth)
  ├── Biometric Registration Service (internal/service/registration.go)
  ├── Face Verification Service (internal/service/verification.go)
  ├── LivenessProvider Interface (internal/provider/provider.go)
  │     ├── FaceTec Integration Adapter (internal/provider/facetec)  ──► FaceTec Server Core (Private Docker/Java)
  │     └── AWS Rekognition Adapter (internal/provider/awsrekognition) ──► AWS Rekognition (AWS SDK for Go v2)
  ├── Encrypted Biometric Data Repository (internal/repository + internal/crypto AES-256-GCM)
  └── Privacy-Preserving Audit Logger (internal/audit)
```

### Centralized API Endpoints
- `POST   /api/biometrics/face/enroll/session` — Validate auth, consent, reauth grant, and 3-sample readiness; create fresh short-lived provider liveness enrollment session bound to `(user_id, device_id, purpose="enroll")`.
- `POST   /api/biometrics/face/enroll/complete` — Atomically consume session, verify live liveness with provider, independently cross-match live reference against captured enrollment samples, encrypt & persist biometric reference, update status to `Enrolled`.
- `GET    /api/biometrics/face/enroll/status` — Return authoritative backend enrollment status, provider, active reference format, consent status, and timestamps.
- `POST   /api/biometrics/face/verify/session` — Check active enrollment exists; create fresh short-lived single-use verification session bound to `(user_id, device_id, purpose)`.
- `POST   /api/biometrics/face/verify/complete` — Atomically consume session, independently verify live liveness AND backend face matching against stored biometric reference, complete login/verification only when all checks pass.
- `POST   /api/biometrics/face/session/cancel` — Cancel an active session cleanly and release provider/backend session locks.
- `DELETE /api/biometrics/face/enrollment` — Revoke biometric enrollment in provider (where supported), securely wipe encrypted biometric references & cached embeddings, and record revocation audit log.

---

## 5. Structured Error Classification (All 23 Canonical Codes)

Every client, Laravel, and Go layer shares the exact structured error codes:
`CAMERA_PERMISSION_DENIED`, `CAMERA_NOT_AVAILABLE`, `CAMERA_INITIALIZATION_FAILED`, `CAMERA_STREAM_INTERRUPTED`, `CAMERA_FRAME_UNAVAILABLE`, `NO_FACE_DETECTED`, `MULTIPLE_FACES_DETECTED`, `FACE_NOT_CENTERED`, `FACE_TOO_CLOSE`, `FACE_TOO_FAR`, `POOR_LIGHTING`, `FACE_IMAGE_TOO_BLURRY`, `FACE_OBSTRUCTED`, `INCOMPLETE_CAPTURE`, `INSUFFICIENT_SAMPLES`, `LIVENESS_SESSION_CREATION_FAILED`, `LIVENESS_SESSION_EXPIRED`, `LIVENESS_SESSION_MISMATCH`, `LIVENESS_NETWORK_TIMEOUT`, `LIVENESS_VERIFICATION_FAILED`, `FACE_MATCH_FAILED`, `BIOMETRIC_STORAGE_FAILED`, `BACKEND_VERIFICATION_ERROR`.

---

## 6. Privacy, Security & Retention Controls

- **Informed Consent**: Required prior to any enrollment session; adult self-consent or school-recorded guardian consent for minors.
- **No Frontend Trust**: Frontend booleans (e.g. `faceVerified: true`) and frontend similarity scores are rejected/ignored by both Laravel and Go.
- **Encryption in Transit & At Rest**: HTTPS/TLS + HMAC-SHA256 internal service signing; AES-256-GCM encrypted biometric templates/references in isolated biometric tables (`face_biometric_enrollments`, `profile_face_photos`) separate from general profile avatars.
- **Server-Only Credentials**: FaceTec Server license/encryption keys and AWS IAM keys exist exclusively in Go server environment variables; never embedded in Blade, JS, Android APK, or iOS app bundles.
- **Replay & Substitution Defense**: Single-use UUID sessions with short TTLs (default 120s), strict `(user_id, device_id, purpose)` binding, atomic compare-and-swap consumption, and per-user frame-hash replay guard.
- **Revocation & Retention**: Immediate user-initiated revocation (`DELETE /api/biometrics/face/enrollment` and consent withdrawal) deletes stored templates, clears embedding caches, calls provider deletion APIs, and writes tamper-evident audit records without exposing raw images or keys.

---

## 7. Cross-Platform Compatibility & QA Matrix

Supported targets verified via automated suites and device QA checklist:
- **Native Android App** (`apps/android_app`): `AndroidFaceLivenessBridge` (FaceTec Android AAR / AWS Amplify Android Liveness + Camera2 lifecycle + origin-checked WebView permission grant).
- **Native iOS App** (`apps/ios_app`): `IOSFaceLivenessBridge` (FaceTec iOS XCFramework / AWS Amplify Swift Liveness + `AVCaptureDevice` lifecycle + `WKScriptMessageHandler`).
- **Mobile & Desktop Browsers**: Android Chrome, iOS Safari (15+), Desktop Chrome, Desktop Edge, Desktop Firefox, Desktop Safari — unified `FaceCameraCapture` lifecycle manager + `FaceLivenessSDK` provider bridge.

---

## Adaptive Local Capture

All local camera flows (registration, login, attendance, borrowed device, peer check) use `captureSequence()` in
`resources/js/attendance-face-guidance.js`, so these rules apply to each of them.

- **Camera:** `preferSmoothVideo()` steps an HD camera running below 20 fps down to 640 x 480 once, before the preview
  starts. Delivered frame rate is then measured, because the advertised rate is often wrong.
- **Outline:** `resources/js/face-outline.js` draws a line around the edge of the detected face. `traceOutline()` takes the outer
  edge of the 478 landmark points, so the line fits a tilted or turned face. It shows as four arcs that close in when
  the checks pass and grow along a faint full line with each captured sample, and it fades out when no single face is
  found. `createFaceFollower()` estimates the position between detections: noise barely moves the line, real movement
  is followed and predicted for at most 70 ms. It shows the raw detection and the state from the checks, and never
  affects them. A green line is not proof of liveness. WebViews without CSS `translate` keep a fixed, centred rounded frame.
- **Outline tracking:** between quality checks the outline runs the face detector on a 320 px copy, up to 30 times a
  second. The landmark model runs in a worker (`face-landmark-worker.js`) and traces the edge up to 5 times a second. Where
  the worker cannot run, a second copy of the model in video mode does it in the page, and `carryOutline()` moves that line with the detector's eye, nose and mouth points in between.
  Positions are timed by the video frame they came from, so the line is drawn for the frame on screen. While a sample is
  taken, quick devices keep looking (`glance()`), and the scan's own landmark check hands its edge over with `learn()`.
  Devices with 2 GB of memory or 2 cores, or where tracing in the page takes over 110 ms (700 ms in the worker), use a plain head shape instead. Where
  even the detector takes over 28 ms a look, the outline only looks while the scan waits for the worker. Head turns reuse the landmarks already found there.
- **Checked area:** `createGuideTracker()` moves and resizes an unseen oval to fit the face, within `guideRange`. A dead band ignores
  detector jitter. `guide_center()` in `scripts/match_profile_face.py` enforces the same range on the server; change both
  together. Away from the middle, the server also requires the full anti-spoof crop to be inside the picture.
- **Distance** is always measured against the full-size oval. A small guide never makes a distant face acceptable.
- **Lighting:** `describeLighting()` only chooses advice (dark, backlit, uneven, too bright). It appears after automatic
  exposure and screen light have had 1.5 seconds to work.
- **Glasses glare:** `measureEyeGlare()` measures the same eye areas, with the same severe limit, as
  `_has_specular_eye_glare()` on the server. The live camera asks the user to tilt their chin down before anything is
  uploaded. Smaller reflections do not block, but sharper frames without them are preferred. Change both together.
- **Green guide** means position and image quality are good. It does not mean liveness or identity has been verified.
  Those stay separate server stages with unchanged thresholds, and blinking is a prompt, not proof of liveness.

Provider sessions through `services/biometric-go` use the provider's own camera screen and are not affected.

## Appearance Changes, References and Re-registration

**References.** A verified sign-in with a strong score can add one *recent look* to the short-lived encrypted reference cache. The enrolled scan and its durable template are never changed by a verification. The recent look must now match the enrolled scan itself at the stricter refresh cutoff (0.528 with the default threshold). Before, matching the previous recent look was enough, so references could move away from the enrolled person one sign-in at a time. The cache records how many entries are enrolled (`enrolled_reference_count`), and an unknown count is treated as one. The cache prefix is now `v2`, so older entries are dropped and rebuilt from the enrollment.

**Suggesting an update.** `FaceEnrollmentAdvisor` counts checks that passed liveness but failed identity, per enrollment version, for 14 days. The third one adds a suggestion to the failure message and to the face registration page. A match or a new registration ends it. It never changes a decision, an attempt limit or an enrollment. FaceTec and AWS checks count too, but only when the provider reports `FACE_MATCH_FAILED`, which it does after its own liveness check has passed.

**Replacing a face** still needs the account password, a fresh single-use session and a live scan. The activity log now records `matches_previous_face` (true, false, or null when there is no readable earlier template). `false` can be a big change in appearance or a different person using a shared password, so review those entries.

**Movement check.** Evidence of non-planar movement must now appear in two compared pairs of samples, not one. Every sample belongs to at least two pairs, so a real blink or head movement shows up twice. The 0.20 px limit is unchanged.

**Liveness reasons.** `LIVENESS_MOTION_INSUFFICIENT` means the face was tracked but stayed too still, so the user is asked to blink or nod. `LIVENESS_UNCERTAIN` means the picture was too unclear to decide, so the user is asked to fix the lens or light. Both are refusals. The limits did not change.

### Measured results, 23 December 2026

Real YuNet, SFace and MN3 models, with the unchanged 0.388 sign-in cutoff. Inputs were two public portraits and one computer-drawn face. **No live people, real haircuts, real glasses or physical phones were tested.** These numbers show how the models react. They are not accuracy, false-accept or false-reject rates.

| Two portraits, condition changed by software | Same person | Different people |
| --- | ---: | ---: |
| Dim (60%) | 0.96–0.98 | 0.14–0.18 |
| Dark (35%) with grain | 0.93 | 0.16–0.20 |
| Very dark (22%) with grain | 0.76, other portrait refused for lighting | 0.15 |
| Very bright (190%) | 0.56–0.82 | 0.15–0.20 |
| Strong light from one side | 0.95–0.99 | 0.14–0.19 |
| Backlit | 0.92–0.93 | 0.12–0.18 |
| 320×240 or 240×180 camera | 0.98–0.99 | 0.16–0.18 |
| Motion blur | 0.92–0.99 | 0.17–0.20 |

| Drawn face, look changed by drawing | Score against the plain drawing |
| --- | ---: |
| Thin, thick or tinted glasses | 0.76–0.81 |
| Stubble, moustache or full beard | 0.95–0.97 |
| Fringe, long hair or shaved head | 0.94–0.96 |
| Makeup or smile | 0.98 |
| Beard or fringe together with thick glasses | 0.74–0.78 |

Because matching had this much room, no matching cutoff or lighting step was changed.

| Simulated photo attack | Accepted before | Accepted now |
| --- | ---: | ---: |
| Held still, shifted, shifted with changing light, or with screen patterns | 0 of 128 | 0 of 128 |
| Tilted back and forth | 11 of 32 | 4 of 32 |
| Paper bent slightly | 13 of 32 | 7 of 32 |
| Dark, grainy picture | 16 of 32 | 14 of 32 |
| Paper bent strongly | 16 of 32 | 16 of 32 |

These attacks used clean digital pixels without the print or screen texture that MN3 looks for, which favours the attacker. All accepted attacks used one of the two portraits; MN3 refused the other. Simulated live movement of the drawn face (1–3° of head sway, blinks, dark and low-resolution video) still passed the movement check in 143 of 143 usable sequences. Larger tracking crops and noise smoothing were also tried. Neither separated photos from live faces reliably, so neither was adopted.

### Anti-spoof crop, 23 December 2026

Real sign-ins were being refused with `LIVENESS_FAILED` on good cameras in good light: 1 of 32 recorded attempts had succeeded. The anti-spoof crop had been moved up toward the forehead, where MN3 is unstable. It is now centred on the detected face again. The 0.90 limit and every other check are unchanged.

Measured on one real phone capture with small random changes in position, angle, size, light and compression. "Passes" means all five sign-in frames pass; the two figures are the early check and the final check, and frames refused early are sent again for the final one.

| Input | Passes before | Passes now |
| --- | ---: | ---: |
| Real face, 1280 px | 4% / 13% | 77% / 100% |
| Real face, 960 px | 2% / 18% | 77% / 100% |
| Real face, 720 px | 7% / 26% | 92% / 100% |
| Real face, 540 px | 65% / 81% | 90% / 100% |
| Simulated screen, print or re-photographed photo | 0% / 0% | 0% / 0% |
| The same screen or print effect at half strength | 0% / 0% | 0% / up to 2% |

This is one person and simulated fakes, not an accuracy rate. Fakes at half strength now score higher per frame than before. The photo attack table above was measured with the earlier crop and has not been repeated.

**Update, same day: this did not fix sign-in.** Three more live attempts at 12:51-12:52 were refused with `LIVENESS_FAILED`. It was not confirmed that the new crop was live by then, but on the faces in two of that user's screenshots both crops fail:

| Input | MN3, old crop | MN3, new crop | Face match (needs 0.388) |
| --- | ---: | ---: | ---: |
| 12:51 screenshot | 0.00 | 0.00 | 0.73 |
| 12:52 screenshot | 0.00 | 0.01 | 0.47 |

The capture in the table above was a saved registration scan with far more contrast than these pictures. Lowering its contrast to a similar level takes MN3 from 0.97 to 0.02. Stretching contrast is not a safe fix: it did not get the live faces to 0.90, but took a simulated flat print to 0.97.

MiniFASNetV2 and MiniFASNetV1SE (Apache-2.0) were tested as replacements and not adopted. Scores are the mean of both models; the share is how many of 25 slightly varied copies reached 0.90.

| Input | Median | Reached 0.90 |
| --- | ---: | ---: |
| 12:51 screenshot, real | 0.94 | 96% |
| 12:52 screenshot, real | 0.58 | 0% |
| Saved registration scan, real | 0.89 | 48% |
| Two fake samples from the model's authors | 0.13, 0.00 | 0% |
| Simulated phone or print held in front of a room | 0.00, 0.01 | 0% |
| Simulated screen filling the frame | 0.79 | 8% |
| Simulated print filling the frame | 0.95 | 76% |

Limits: one person, two screenshots with the guide drawn over them rather than original frames, and mostly simulated fakes. The simulated print is close to a soft, low-contrast real picture, so it cannot settle how the models treat real prints. Choosing a model or limit needs original frames from several consenting people, and real photos and screens held up to the same cameras.

**Real camera results.** `FaceLivenessShadow` recorded every model's score on original sign-in frames for one consenting account. Each cell is the range over the scan's frames; the pair column is the lower of the two MiniFASNet scores.

| Scan | MN3 | MiniFASNet pair | All frames at 0.90 |
| --- | ---: | ---: | --- |
| Real face, phone, 13:16:08 | 0.001-0.002 | 0.24-0.73 | no |
| Real face, phone, 13:16:17 | 0.001 | 0.61-0.89 | no |
| Real face, phone, 13:16:35 | 0.000-0.001 | 1.00 | yes |
| Real face, phone, 13:16:51 | 0.001 | 0.92-0.97 | yes |
| Real face, phone, 13:17:11 | 0.000-0.001 | 0.96-0.98 | yes |
| Photo held to a computer camera, 4 scans | 0.03-0.93 | 0.00-0.09 | no |

**In use for everyone since 24 December 2026.** Accounts in `face_match.context_pad_user_ids` (`*` means all) are checked by the MiniFASNet pair instead of MN3 at registration, sign-in and face check-in. Both models must reach the same 0.90 limit, and the same early and final rules apply. Peer Snap uses the pair for the classmate too, with its own limit. If the model files are missing, MN3 checks everyone. `FACE_CONTEXT_PAD_USER_IDS=2` limits the pair to one account again, and an empty value turns it off.

Limits: one person, one phone for the real scans, and one photo setup on a different camera for the fakes. Not yet tested: a photo or video shown to the phone's own camera, a print, a real face on a computer camera, and other people. The owner chose to widen it to everyone with these limits known; see "Men and women" below. Two of the five real scans still fail; distance to the camera did not explain it. Score recording stops at `face_match.shadow_until`; then remove `FaceLivenessShadow` and `scripts/face_shadow_liveness.py`.

### Men and women, 24 December 2026

Public labelled photos were run through every check: 4,500 FairFace photos (CC BY 4.0) of people aged 10 and up. 1,921 were front-facing and passed every picture check. These are web photos, not camera scans, so compare the columns with each other. They are not pass rates for this app. The photos are not in the repository.

| Check | Men | Women |
| --- | ---: | ---: |
| Face found | 87.4% | 91.0% |
| Refused as blurry (aligned face) | 6.6% | 7.2% |
| Refused as covered | 0.2% | 0.2% |
| Refused for light | 0.4% | 0.4% |
| MN3 at 0.90 | 86.6% | 83.4% |
| MN3 at 0.90, Southeast Asian, front-facing | 88.4% | 73.8% |
| MiniFASNet pair at 0.90 | 72.8% | 76.1% |
| MiniFASNet pair at 0.90, Southeast Asian, front-facing | 76.0% | 67.7% |

MN3 refuses bright faces more often, and women's faces were brighter in these photos. Darkening bright faces made MN3 worse, so it was not adopted.

| Single frames at 0.90 | MN3 | Pair |
| --- | ---: | ---: |
| Owner's real face, 4 webcam videos | 1 of 46 | 28 of 46 |
| Photo on a phone, 2 webcam videos | 9 of 30 | 1 of 30 |
| Simulated phone or print held in front of a scene | 79 of 317 | 0 of 317 |

These are simulated or single-person results, and no single check stops every fake. The movement check still applies.

**Matching.** Two different women from the same FairFace group reached the 0.388 sign-in cutoff 2.5 times as often as two different men. `scripts/face_average.py` now removes the part of a template that most faces share, and a frontal match must pass both the plain and the new score. It can only refuse more, never accept more, and the cutoffs did not change.

| | Before | Now |
| --- | ---: | ---: |
| Different men, same group, at 0.388 | 0.24% | 0.20% |
| Different women, same group, at 0.388 | 0.59% | 0.34% |
| Real photo pairs of one person refused at 0.388 (740 LFW pairs) | 1.89% | 1.89% |
| Same pairs refused at 0.363 | 1.22% | 1.35% |

**Camera page.** The page's own checks were run on 1,500 of these photos with the real MediaPipe models: 53.2% of men and 58.2% of women passed the sign-in checks, so they were left alone.

**Distance.** The pair looks at the face with its surroundings, so it needs room around the head. The same photos and videos, cropped tighter:

| Face height as a share of a 3:4 picture | 0.38 | 0.46 | 0.54 | 0.62 | 0.70 | 0.80 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Men, real | 69.8% | 72.2% | 71.0% | 61.9% | 46.4% | 29.9% |
| Women, real | 71.0% | 72.9% | 75.5% | 66.7% | 57.4% | 42.0% |
| Owner's webcam videos, real | 63.4% | 65.9% | 75.6% | 70.7% | 48.8% | 4.9% |
| Photo on a phone, 2 webcam videos | 0% | 3.8% | 0% | 0% | 0% | 0% |

The page used to ask computer users to come closer until about 0.59, and never asked anyone to move back. `createBestPictureHold()` now asks for closer only below about 0.53, and on every device asks to move back above about 0.68. The range is wide because live scans on the owner's webcam did better fairly close, where the screen adds light. It is still advice for at most 10 seconds and changes no limit.

Taking the median of shifted crops, brightening or smoothing the picture first did not help real faces. Averaging the two models helped by 3 to 10 points but also let more fakes through, so the lower score still decides.

Limits: a gap remains. LFW has no gender labels, so refusals of the right person were not split by gender. The offset was chosen on the same 740 pairs that measured it. Single photos were compared, while a sign-in needs all five frames to match.

### Capture checks, 23 December 2026

Run with real MediaPipe in headless desktop Chrome on a generated drawing (`tests/browser/face-guidance-smoke.mjs`). Run one browser at a time: parallel software-rendered browsers starve each other and time out.

| Scenario | Result |
| --- | --- |
| Quick sign-in, plain drawing | 5 samples in 1.5 s |
| Quick sign-in, drawn glasses | 5 samples in 1.5 s |
| Dim room with a changed hairline / heavy grain / face off centre | 5 samples in 1.6 s / 1.9 s / 1.5 s |
| White reflection on both lenses | Refused before upload, glare named |
| Blurred, outside the oval, cut off by the frame | Refused, no samples |
| Face lost for 2.5 s, then back | Restarted the samples without restarting the camera, 5 samples |
| 4x CPU slowdown / simulated phone overheating | 5 samples in 5.1 s / 3.7 s |

A fully white lens used to be reported by the server as a covered face. It is still refused, but now as glare.

### Light on a laptop webcam, 23 December 2026

One laptop webcam (1280x720), one person and one photo of them. The score is the lower of the two MiniFASNet scores for each picture; a scan needs a middle score of 0.90.

| Brightness of the face (0-255) | Real face: pictures, middle score, share at 0.90 | Photo: pictures, middle score, share at 0.90 |
| --- | --- | --- |
| Under 90 | 25, 0.21-0.24, 0% | 3, 0.72, 33% |
| 90-105 | 15, 0.81, 47% | 2, 0.31, 0% |
| 105-130 | 13, 0.98, 92% | 15, 0.00, 0% |
| Over 130 | 10, 0.98, 80% | 19, 0.02, 5% |

In dim light the webcam adds grain, and the two groups overlap. A lower limit would therefore let photos in, so the light has to improve instead. The brighter real pictures came from video recordings, whose compression also removes grain, so the exact level still has to be confirmed with live scans in good light. A phone passed at about 83, so one level may not suit every camera.

This webcam also keeps its brightness setting after the page releases it. Pages stop the camera straight after `CameraLighting.stop()`, so the old value was never put back and each scan started brighter than the last (0, 8, 17, 25). `stop()` now restores it through a short-lived copy of the track, and remembers the camera's own value in `localStorage` until that has worked.

Raising that setting adds no light. Making the same pictures paler lowered the real face and left the photo refused: random groups of five from the second video would pass 34% of the time as recorded and 1% when washed out, and the photo 0% both times. The site therefore no longer raises camera brightness; it uses exposure and screen light, and only trims brightness in glare.

### Weak cameras, dim rooms and far faces

Each sample is the average of the chosen picture and the next three camera frames, lined up on the face (`createFrameStack()` in `face-frame-stack.js`). Sensor grain differs between frames and fades, while the face stays. No detail is invented and no server limit changed. If the head moved, or the average would blur the face, the original picture is sent. It takes about a tenth of a second per sample and at most 0.28 seconds.

Measured with the real browser code on 21 real moments from recorded webcam videos, with light and grain changed by software: pictures confirmed as a live person went from 33% to 81% in dim light, and from 71% to 86% in better light. Fewer phone photos passed in both. This is one person and one webcam, so tries by more people are still needed.

A face that is too far for a scan is now found by looking at the middle of the picture on its own (`createFarFaceFinder()`), only to say "Move closer to the camera." Tried and not adopted: accepting smaller faces, cropping around a far face, brightening dim pictures, and averaging eight frames.

On computers (`pointer: fine`), `createBestPictureHold()` first asks for a closer face or for light in front of the user. Both hints share one short wait per scan (see "Distance" below for the current limits). The scan then goes ahead, so nobody is blocked. The hints are advice only and change no server limit.

With more light, one of four live sign-ins on this webcam passed; two were near misses and one had glare. This webcam stays less reliable than the phone, which passed three of three.

Distance, same webcam: from 15:26 to 17:43, 1 of 14 real scans passed with the face under 27% of the picture's width, and 2 of 3 passed above that (the third had glare). Distance alone is not the proven cause: in the recorded videos the same face scored about 0.99 from 20% to 32% and only dropped when closer. Sitting closer also brings the screen's light nearer.

All 30 real scans on this webcam from 15:24 to 20:18 were then grouped by the brightness of the face: 3 of 9 passed at 115 or more, and 0 of 21 below. Device authorization uses the same camera code and failed for the same reason. Two changes follow from that, on computers only. The wait for a better picture now asks for 115 instead of 90, for up to 10 seconds, and then scans anyway. When the face is under 122, the page around the scan window turns warm white, because the strip around the preview gave almost no light (average screen brightness went from 31 to 171 on the device authorization page). The liveness limits are unchanged. Six of the nine brighter scans still failed, so this should help but does not make this webcam reliable, and the page light has not yet been measured on a real face.

A screen recording at 20:43 showed the first version of the page light switching off again after less than a second in both recorded scans. It had raised the face from 41 to 153 and from 62 to 169, but the webcam was still set for a dark room, so the face glared briefly and the light was blocked for the rest of the scan. The light now gets two seconds to settle, is softened to 60% and then 35% if the glare stays, and only then switches off. No samples are taken while it is changing, within the same 10 second limit. In that session 1 of 10 finished real scans passed (brightness 106, face 0.30 of the picture width); the refused ones were at 81 to 99.

### Phone pictures, 30 December 2026

One account made nine scans on one phone that day, and one passed. The three head turns passed in all eight that reached them, so these were real heads. Five were refused as `LIVENESS_FAILED`, one as `LIVENESS_UNCERTAIN`, one as blurry, and one had an expired or incomplete ticket. V1SE gave the lower score in nearly every refused picture.

- **Too little around the face.** V1SE was trained on a view four times the face. The phone sent 9:16 pictures with the face at 0.40 to 0.61 of the width, which leaves room for about 1.6 to 2.5 times. In two of the owner's webcam videos with a smaller face, giving V1SE more of the scene raised its median from 0.75 to 0.97 and from 0.85 to 0.99. Phones now ask for a 4:3 picture, which most front cameras use natively and which shows more at both sides. "Move back a little" now appears on phones above 0.60 instead of 0.68.
- **First sample too early.** In several refused scans the first picture was much darker (95, then 118 to 122) or softer (28 or 37, then over 80) than the next. One bad picture refuses the scan. `createStabilityWindow()` now also waits for light and focus to settle, for at most 1.5 seconds.
- **Server faults.** `MATCHER_TIMEOUT` no longer uses up a try, and on device authorization `MATCHER_UNAVAILABLE` no longer does either.

No server limit changed. One phone photo in the same webcam videos also scored higher on V1SE with more of the scene, but V2 kept nearly all of its pictures out (at most 13% passed both, 4% at 2.8 times). Not yet measured: live scans with the new picture shape, and photos held up to a phone.

### Outline accuracy and surroundings, 30 December 2026

The drawn line was compared with a full landmark check of the exact video frame on screen, using webcam videos in a phone-sized page.

- **Outline.** In a 10 fps webcam clip with a turning head, the line was more than 15% of the face's width off in about 24% of readings (4 runs), and in about 4% after the change (3 runs). It now goes by the time of the video frame, ignores a second reading of the same frame when it learns the speed, and reuses an older edge only while the head has not turned (`turned`). Clips of a face looking forward measured about the same as before. Single runs differ a lot, so compare several.
- **Light from behind.** Phones now also show "Bright light behind you. Turn to face it." when the face is dark (below 80) and the background at least 45 brighter.
- **After a refusal.** When the server refuses a scan over the live-person check, light or picture quality, `noteScanResult()` makes the next scan on a phone ask for more room (.55 instead of .60) and more light (90).
- **No steady moment.** After 4 seconds of good pictures without a finished scan, `easeMovement()` allows up to 1.5 times the movement. It stays below the server's own limit.
- **Fast devices in changing light.** `createStabilityWindow()` keeps enough history to cover the steady time. Before this, a scan that had to wait for the light could never start.

The advice stops after 10 seconds per scan and never blocks one. No server limit changed. Not yet measured on a real phone.

### The line and the arrow stay with the face, 31 December 2026

On the owner's phone the green line sat about 15% of the picture above the face. Run on that same screenshot, the detector and the landmark model both put the line exactly on the face, so the line was late, not wrong: every landmark check held up the page, and the camera picture went on without it.

The landmark checks now run in a worker (`face-landmark-client.js`). The page waits for the answer and keeps moving the line meanwhile. If the worker cannot start, fails or does not answer within 4 seconds, the check runs in the page as before; phones with 2 GB of memory or less always do that. On 10 pictures the worker and the page gave exactly the same points, so the checks themselves did not change.

Measured on a laptop with a camera feed of a moving face, page and worker slowed down 4 times. "Off" means by more than 15% of the face's width.

| | Before | After (2 runs) |
| --- | ---: | ---: |
| Time the line was off | 17% | 3%, 8% |
| Longest freeze after the start | 596 ms | 280 ms, 256 ms |
| Fifth picture taken after | 9.5 s | 8.1 s, 8.7 s |

The turn arrow used to be fixed to the edge of the picture at half its height. `placeArrow()` now puts it beside the face, at the height of the face, and it stays there during the turn. A real phone was not measured.

### Time to get in position, 31 December 2026

At check-in no picture is taken until the student is ready. While the face is not in place the page only says what to change, and this waiting does not count as a failed scan. Once the face is in place a 3 second countdown runs ("Get ready"). Shaking does not stop it; losing the face for more than a second starts it again.

The limits grew with it: one face check may take 150 seconds, or 180 with head turns (before: 70 and 110). A scanned code stays usable for the same student and class for 180 seconds, and at most 420 seconds with retries (before: 100 and 180). The place is still measured again when the pictures are sent. Sign-in keeps its old limits.

The page's own time covers only the camera. The server accepts a finished check for another 45 seconds (`SEND_SECONDS`), because the phone still has to measure the place and send the pictures. A check that ran out of time does not count as a failed face. Choosing the fingerprint first no longer shortens the time for the face.

If the internet drops or the place is not clear, the page keeps the finished check for that time and offers "Send again" or sends it after the next location check. The place is always measured again. The same check can be accepted only once.

Saving a face has the same 3 second countdown and 150 seconds for the camera. The server's 70 seconds start only when the person taps Register. If the save gets no answer within 35 seconds, the page asks the server whether the face was saved before it offers a new scan.

### Slow phones, 31 December 2026

- One missed landmark check no longer throws away the pictures taken so far. Before, a miss on a phone that needs 450 ms or more per check looked like a face that left.
- The worker's 8 seconds to start begin after its files are downloaded, so a slow connection does not turn it off.
- In head turns the traced line is carried along by the quick detector. Before, it was never shown when a check took 150 ms or more.
- Head turns: notes such as "Other way" stay for 1.8 seconds. A phone held to one side is told which way to turn. Starting to turn within 0.7 seconds after a late arrow goes away is no mistake. A second person in the picture pauses the turns.
- On slow phones, where checks are 200 ms or more apart, one picture of a head that turned too early is a mistake; on faster ones it still takes two. Replayed recordings got through less often: at 2.5 checks a second 43% before and 27% now for made-up ones, and 47% and 10% for one real recording. At 14 checks a second nothing changed (26.8%). Simulated people passed about as often as before, or more often.

### One quick scan everywhere, 31 December 2026

The attendance page was the last one on the older scan: a third of the movement allowed per reading, a countdown, five pictures spread over a longer time and a Confirm button. On a hand-held phone it stayed on "Hold still" with every check green. It now uses the same quick, hands-free scan as sign-in, and `buildFaceLoginPayload()` waits until the ticket is old enough. The server's checks are the same for both.

Measured with a webcam recording of the owner in a phone-shaped picture with made-up hand shake: all five pictures took about 14 seconds before and 3 to 8 after. The server's live-person scores were 1.0 for both, and a phone photo stayed at 0.0 to 0.01. A real phone was not measured.

Every scan also started over whenever saving a picture took longer than 1.4 seconds, because that time counted as a lost face. Under strong made-up shake on a busy computer, 3 of 6 scans ran out of time and the others took 25 to 37 seconds. Now the time spent on saving does not count, and the same six took 6 to 9 seconds. A face that is really gone for 1.4 seconds still starts the scan over.

### Device authorization without a code, 23 December 2026

By the owner's decision, a passed live face check on the device authorization page now signs the student in and opens the dashboard for every student. The SMS, email or recovery code step is skipped. The session stays temporary, the device is not remembered, and each grant is recorded as `device_auth_granted` with method `face`. This leaves the password and the face check as the only protections on an unrecognized device, and most accounts still use the MN3 liveness model. Photo and video tests on a phone camera are still open. Set `DEVICE_AUTH_REQUIRE_CODE=true` to bring the code step back.

### Limits

- The built-in liveness check cannot reliably stop a moving, bent or dark photo, or a video of the real person. Where that risk matters, configure FaceTec or AWS Face Liveness, or require a second factor (`face_verification_additional_factor`).
- Raising the movement limit would block more photos but could lock out people who sit still. It needs recordings of consenting people first. Use `tests/python/validate_face_profiles.py` for that study.
- Natural ageing, real glasses reflections, iOS and Android cameras, and different skin tones were not measured.

## Head turns on unrecognized devices

A sign-in with a face on a device that is not registered to the account, and every device authorization, can ask for three head turns after the five frontal samples. The server picks one of six orders, with both sides in each, keeps it in the ticket, and measures the turns itself.

- `scripts/face_head_turn.py` maps the eyes and mouth corners of each turned picture back onto a frontal one. A flat photo or screen leaves the nose in place, however it is tilted. A real head moves it sideways by at least 0.30 eye distances. The frontal picture must also pass the full match limit, and each turn needs one picture that shows both the depth and the same head. Up to three pictures are sent per turn, because single genuine pictures often fail: in the user's near video 29% of pictures at a medium turn matched below 0.20. This first version, with one picture per turn, refused three genuine scans in a row.
- `resources/js/face-head-turn.js` guides the person and keeps pictures as the head passes through the turn, also when tracking loses the face. Nobody has to hold still. Its limits are only for guidance.
- **Recordings (25 December 2026):** the page shows each arrow only after the person looks straight ahead for a random 0.5 to 2.5 seconds. Turning before it, turning the other way, or not turning within 2.5 seconds is a mistake. One is forgiven, the second stops the scan. Before this, the page waited until the right turn came along.

  | Replayed against the page, 70 ms per picture | Two turns, no waits | Now |
  | --- | ---: | ---: |
  | Two recorded videos of the owner turning, looped | 100%, 100% | about 3%, 3% |
  | Made-up recordings at many speeds | 100% | about 16% |
  | Tilted phone photo | 0% | 0% |
  | Simulated people, quick or slow to react | not measured | 100% |
  | Simulated people who go the wrong way 15% of the time | not measured | about 89% |

  **Slow is no mistake (31 December 2026):** a real phone scan stopped before its first turn. The page asked for a turn while it still waited for a straight look, wanted that look straighter (0.10) than the five samples do, and gave up after 12 seconds. Now the page asks for a turn only while an arrow shows, the straight look may be 0.14 off after 1.5 seconds, and only the time of the whole check counts. Not turning within 2.5 seconds starts that turn over with a new random wait. Turning too early or the other way still counts, and one is forgiven. Two people in the picture are now named as the reason.

  | Replayed against the page, 70 ms per picture | Before | Now |
  | --- | ---: | ---: |
  | Two recorded videos of the owner turning, looped | 11.0%, 0.3% | 11.3%, 0.5% |
  | Made-up recordings | 17% | 20% |
  | Simulated people who are slow to react (about 2 seconds) | 44% | 100% |
  | Simulated people who are not ready for half of the arrows | 31% | 100% |

  A longer time to react was tried and not used: 3.5 seconds let 30% of the made-up recordings through. In the owner's videos the server accepted all 14 pictures that were 0.10 to 0.14 off by the page's reading.

  **Turning too little (31 December 2026):** a turn counts from about 37 degrees, and many people stop near 28 so they can still see the screen. They got one new arrow after another until the time was up. The page now says "Turn a little more", does not start over while the head is well on its way (up to 5 seconds), and vibrates when a turn is done. The turn itself was not made smaller: in the owner's videos the server read a turn as smaller than the page did, and refused 6 of 14 pictures between 0.30 and 0.40. A turn finished within 0.4 seconds of the arrow now counts as too early, because nobody can react that fast. A crooked first picture is swapped for a straighter one before the first arrow, or one side needs a larger turn.

  | Replayed against the page | Before this change | After |
  | --- | ---: | ---: |
  | Two recorded videos of the owner turning, looped | 12.8%, 0.3% | 11.9%, 0.1% |
  | Made-up recordings | 21% | 27% |
  | Simulated people who first turn only 28 degrees | 0% | 100% |

  The people are simulated, so real tries are still needed. This part runs in the page, so it stops recordings held up to the camera, not a changed page.
- The normal frontal, liveness and match checks are unchanged and still run after the turns pass.
- `FACE_TURN_CHECK_USER_IDS` lists the accounts that need it. `*` means everyone and an empty value turns it off. The default is user 2 while it is being tested.
- A recognized device skips the turns through its signed device ticket. Attendance scans use their own setting, below.
- **Strict check-in (31 December 2026):** The accounts in `FACE_ATTENDANCE_STRICT_USER_IDS` (none by default, `*` for everyone) and every test class ask for the same turns at each face check-in, also on a recognized device. The answer window is then 110 instead of 70 seconds. The page opens on face, and the student may choose the fingerprint instead. A fingerprint only proves that the finger is saved on the phone, so the teacher of a test class sees "Fingerprint only" beside that student. For a student with a saved face, `FingerprintCheckIn` adds three rules: only the Android app's fingerprint counts (a browser passkey may open with the phone's PIN), a newly saved fingerprint counts after one face check-in, and about one in three classes (`FACE_ATTENDANCE_FINGERPRINT_SPOT_CHECK`) asks for the face as a surprise check. The app's key is also cancelled by Android when a finger is added to the phone.
- The older `biometrics/face/verify` route has no turns, so its local path refuses to sign in these accounts on an unrecognized device.
- Each check adds a `face-head-turn` row with numbers only to `activity_log`.

The limits come from one person, one webcam and one phone photo (23 December 2026), so check the logged numbers of more people before adding accounts. The turns do not stop somebody who picks the right clip by hand for each arrow, a changed page, a synthetic camera, or a live deepfake.

### One face, one account, 28 December 2026

`FaceOwnershipGuard` compares every new registration with the saved face of every other student and teacher, and refuses a face that another account already has. The person is not told whose account it is; the activity log names it for admins. Registrations are saved one at a time. Faces saved before templates were kept have only a photo, so a scheduled task turns ten of them into templates every ten minutes. A deleted account or a removed face no longer counts.

One registration is compared with the whole school, so the sign-in limit would refuse far too many people who only look alike. The guard uses the same score with its own limit, `FACE_DUPLICATE_THRESHOLD`, 0.55. It was measured on 8,317 usable LFW photos of 5,458 people (14.9 million pairs of different people). LFW is a mixed group, so the FairFace same-group rates above were used to estimate people from one group. The photos are not in the repository.

| Limit | Duplicate missed, 1 photo each | Duplicate missed, 2 photos each | New person wrongly refused, 1,000 registered: men | Women |
| ---: | ---: | ---: | ---: | ---: |
| 0.50 | 7.0% | 0.9% | 2.09% | 4.25% |
| 0.52 | 11.2% | 0.9% | 0.83% | 1.67% |
| **0.55** | 16.8% | 1.5% | 0.26% | 0.44% |
| 0.58 | 22.8% | 3.3% | 0.09% | 0.15% |

Limits: web photos, not camera scans. The one-group columns are an estimate, compare single photos, and leave out relatives. Identical twins will usually be refused.

### Identical twins, 28 December 2026

An admin can confirm two students as identical twins on the student page (password required, written to the activity log). Both can then register, and nobody else can take either face. The scan cannot tell identical twins apart for certain, so `FaceTwinService` adds two rules for them:

- **Closer to themselves than to their twin.** The matcher compares the live face with both saved faces. The average difference over the five pictures (`twin_margin`) must be at least `FACE_TWIN_MARGIN`, 0.05. Anything less is refused as `TWIN_UNCERTAIN`. No recent look is kept for twins.
- **Their own phone.** Face sign-in and face check-in need a phone already linked to the account. On a borrowed phone the face alone is not enough and a code is always needed. A classmate's phone cannot check a twin in.

A confirmation cannot be removed while both faces are registered, because nothing would keep them apart. The 0.05 margin has not been measured on real twins. The phone rule is the stronger of the two.

### Lighting, handheld angles and appearance changes, 1 January 2027

- **Harsh shadows and backlighting (`detect_primary_face`, `face_head_turn._find_face`).** Close-up faces with strong one-sided window shadow or bright backlighting can drop YuNet (`yunet.onnx`) below `0.90` at `640–960 px` while scoring `~0.80` at `352–480 px`. When the `0.90` primary, low-light lift and denoised passes find no face, detection retries on a shadow-balanced copy (`96×96` log-luminance envelope quotient + `6×6` CLAHE) across `det_scale`, `480 px` and `352 px` (`>= 0.74` single-face confidence, `0.70` multi-face bystander veto, `0.90` restored in `finally`). Quality, liveness and SFace still use the original camera pixels. On synthetic and portrait test images with `yunet.onnx`, harsh side-shadow detection went from `2/12` to `12/12` and backlit detection from `9/12` to `12/12` (`0/10` non-face false positives).
- **Newly shaved faces, beards, haircuts and ambient colour casts (`normalize_face_lighting`, `_inner_face_tone_stats`, `inspectFace`).** Adaptive gamma is now anchored on the 25th–90th percentile mean of upper-mid facial skin (`[30:74, 22:90]`), excluding the moustache/beard/chin zone (`74..112`), hairline/bangs (`0..29`), dark eyeglass rims (`< p25`) and specular reflections (`> p90`), while damping extreme `LAB` colour casts outside `[126..148]` / `[126..156]` by `65%`. Growing or shaving off a dark beard shifts upper-face gamma by `< 2` grey levels and keeps `0.998` cosine compatibility with existing stored templates (`sface.onnx`), and dark beards with well-lit cheeks no longer trip low-light rejection. Flattening aligned crops with spatial Retinex was tested on `sface.onnx` and not adopted because removing natural 3D shading lowered genuine match scores; switching `ContextPad` resizing from `INTER_LINEAR` to `INTER_AREA` was tested on `minifasnet-v2.onnx` and rejected because `INTER_AREA` smoothed out RGB screen subpixel grids.
- **Handheld phone angles, arm's-length framing and anti-ghosting frame stack (`face-capture-quality.js`, `face-frame-stack.js`, `camera-lighting.js`, `qr-verify.js`).** Browser liveness bounds (`roll <= 18°`, `yaw <= 0.20`, `pitch 0.30–0.78`, `minOval 0.34`, hold hysteresis capped at `22.5°` / `0.225` / `0.285–0.795`, plus off-centre top margin check) now sit strictly inside server bounds (`roll <= 24.8°`, `yaw <= 0.23`, `pitch 0.28–0.80`, `minOval 0.31`, `face_head_turn` front offset `0.22`), eliminating browser-accepted frames that previously failed on the server as `LIVE_POSE_MISMATCH` or `LIVE_FACE_TOO_SMALL`. `createFrameStack()` checks `8×8` block averages (`maxBlockDiff <= 24`) so sudden movement during the 280 ms 4-frame burst is skipped rather than ghosted while sensor grain still averages down. QR check-in passes its `.camera-viewport-card` stage and card surround to `CameraLighting`.
- **Enrollment diversity, quality-weighted 5-frame fusion and 14-day recent-look retention (`enroll_frontal`, `_frontal_pipeline`, `FaceReferenceEmbeddingCache`).** Enrollment keeps the sharpest frame at `[0]` and places the most pose/expression-diverse validated companion at `[1]`, and verification appends an L2-normalized enrolled centroid. Live verification computes a chunk-consistent blur- and pose-weighted 5-frame prototype (`_fuse_embeddings`): every frame must remain `>= max(0.30, threshold - 0.055)` (`0.308`) with continuous intra-burst identity (`min(adjacent) >= cutoff`, `min(anchors) >= threshold`), rescuing a single mid-blink or nod dip when 4 of 5 frames and the fused prototype pass `cutoff` (`0.388`) and saving the denoised prototype for `adaptive_live_embedding` when anchored to enrolled references at `0.528`. Verified recent looks are retained in `FaceReferenceEmbeddingCache` for 14 days (`1,209,600 s`, matching `FaceEnrollmentAdvisor`) instead of expiring after 24 hours between class days. All match thresholds (`0.363` / `0.388`), `distinct_score` demographic de-biasing, `0.90` PAD cutoffs and movement requirements remain unchanged.

### Faster live capture and verification, 2 January 2027

- **Early pre-warming and zero-copy worker startup (`attendance-face-guidance.js`, `face-landmark-client.js`, `device-authorization.js`, `camera-face-enrollment.js`, `login.blade.php`, `peer-snap.blade.php`).** `acquireLandmarker()` transfers the pre-fetched `face-landmarker.task` `ArrayBuffer` zero-copy to `face-landmark-worker.js` as `modelAssetBuffer` instead of discarding it and re-fetching 3.8 MB inside the worker. Device authorization, face replacement (on consent check), sign-in (while typing the account ID) and Peer Snap (in parallel with `getUserMedia`) now warm MediaPipe WASM/TFLite before the live video stream starts, cutting cold model startup in headless Chrome from `1,266 ms` to `308–491 ms` (`0 ms` perceived wait once warm).
- **Browser capture, adaptive frame stacking and JPEG encoding (`face-capture-quality.js`, `face-frame-stack.js`, `attendance-face-guidance.js`).** `resolveCaptureLimits` bounds `baseline` as well as `balanced` liveness previews to `960 px` from frame 1 (keeping `1,280 px` for confirmed `fast` 8-core profiles and non-liveness review), `findLandmarks` sends a `<= 640 px` view to the worker and runs concurrently with `createFrameStack().improve()` when the worker is active, `improve()` skips extra-frame waits on already-bright low-grain samples (`noiseRatio < 1.38`, `faceLuma >= 115`) while keeping 2- to 4-frame anti-grain stacking in dim or noisy rooms, `encodeFrame()` remembers the winning JPEG quality across samples, and `captureHeadTurns()` encodes all turn pictures in parallel. In headless Chrome with real MediaPipe, `1280×960` capture time dropped from `4,871 ms` to `2,706 ms` (`44%` faster) and 4× CPU-throttled capture dropped from `7,505 ms` to `6,468 ms` (`1.04 s` faster).
- **Progressive 2-chunk streaming and parallel check-in GPS (`attendance-face-guidance.js`, `qr-verify.js`).** `captureSequence()` now streams frames `2..3` immediately when sample 4 is captured (in addition to frames `0..1` at sample 2), with idempotent index tracking in `createChunkStreamer()`. On QR check-in (where the 3 s countdown already exceeds `MIN_ELAPSED_MS`), 4 of 5 frames are now precomputed on the server during capture instead of only 2, and post-scan GPS verification (`getFreshStablePosition`) runs in parallel with `buildFaceLoginPayload()` while "Send again" still measures a brand-new location.
- **Python matcher, optical-flow caching and warm multi-threaded daemon (`match_profile_face.py`, `face_context_liveness.py`, `FaceMatcherProcess.php`, `face_match.php`, `docker/start.sh`).** `check_frontal_sequence()` caches anchor Shi-Tomasi keypoints (`_prepare_motion_anchor`) and stops running redundant `calcOpticalFlowPyrLK` + `RANSAC` pairs once the motion quorum (`tracked >= count // 2`, `confirmed >= 2`) is proven while still checking every frame for duplicates (`NORM_L1 >= 0.30`) and box jumps (`<= 0.16`), cutting sequence liveness time by `48%` (`14.6 ms -> 8.0 ms`). `_frontal_sample()` skips the 3-channel chroma glare blur on frames that pass PAD, `ContextPad.score()` short-circuits `v1se` when `v2 < 0.35`, `_frontal_pipeline()` reuses enrolled reference scores during adaptive refresh and twin checks, `FACE_MATCH_THREADS` defaults to `adaptive` (verified bit-for-bit 2-thread execution), and the Unix-socket daemon pre-warms its ONNX models on startup with a 30-minute idle unload (`1,800 s`). Combined with 2-chunk streaming, final post-capture server verification on the real ONNX models dropped from `239–306 ms` (3 raw frames on 1 thread, plus `283–611 ms` on cold loads) to `64–77 ms` (1 raw frame on 2 threads, `~4×` faster). All match thresholds, PAD cutoffs, replay locks and liveness rules remain unchanged.
