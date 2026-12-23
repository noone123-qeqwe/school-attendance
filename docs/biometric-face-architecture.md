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
- **Guide:** `createGuideTracker()` moves and resizes the oval to fit the face, within `guideRange`. A dead band ignores
  detector jitter. `guide_center()` in `scripts/match_profile_face.py` enforces the same range on the server; change both
  together. Away from the middle, the server also requires the full anti-spoof crop to be inside the picture.
- **Distance** is always measured against the full-size oval. A small guide never makes a distant face acceptable.
- **Lighting:** `describeLighting()` only chooses advice (dark, backlit, uneven, too bright). It appears after automatic
  exposure and screen light have had 1.5 seconds to work.
- **Green guide** means position and image quality are good. It does not mean liveness or identity has been verified.
  Those stay separate server stages with unchanged thresholds, and blinking is a prompt, not proof of liveness.

Provider sessions through `services/biometric-go` use the provider's own camera screen and are not affected.
