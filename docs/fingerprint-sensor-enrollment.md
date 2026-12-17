# Adaptive fingerprint registration and verification

The Android implementation lives under `apps/android_app/app/src/main/java/com/school/attendance/biometrics/enrollment/`. The app links a public-key credential to an account. Android manages the biometric enrollment used to authorize that key. Browsers and installed PWAs use a platform WebAuthn authenticator with user verification required.

The stage tables describe responsibilities inside a compatible trusted sensor subsystem. They are design contracts, not measurements of a phone’s internal algorithms. The shipping app uses Android’s public biometric APIs. It includes no external scanner SDK or privileged driver.

---

## Privilege & Execution Boundaries (Conceptual vs. Application-Exposed)

Modern operating systems and silicon vendors isolate fingerprint hardware so ordinary applications cannot read raw biometric data or forge enrolled templates. Every stage in this architecture is explicitly tagged with an `ExecutionBoundary`:

| Boundary | Code Enum | Who Executes It | Exposed to Standard Third-Party Android / Web Apps? |
| :--- | :--- | :--- | :--- |
| **Application-Exposed** | `APP_EXPOSED` | Application via documented public SDK APIs | **Yes** — boolean hardware feature detection (`PackageManager.FEATURE_FINGERPRINT`), readiness & strength (`BiometricManager.canAuthenticate`), delegated verification (`BiometricPrompt`), hardware-backed `AndroidKeyStore` key binding (`CryptoObject`), WebAuthn `navigator.credentials`, and OS enrollment delegation (`Settings.ACTION_BIOMETRIC_ENROLL` on API 30+). |
| **OS-Delegated** | `OS_DELEGATED` | OS biometric framework initiated by the app | **Initiation only** — the app hands off enrollment; all internal acquisition, sample counting, and template writes stay inside the OS and hardware. |
| **HAL / Vendor Driver** | `HAL_OR_VENDOR_DRIVER` | Android `IFingerprint` AIDL HAL, kernel/OEM driver, or certified external hardware SDK | **No** on standard Android devices (`MANAGE_FINGERPRINT` / `USE_BIOMETRIC_INTERNAL` are `signature|privileged`). **Yes** only on privileged system components or when an explicit, certified external scanner SDK (e.g., USB optical platen) is attached. |
| **TEE / StrongBox** | `TEE_OR_STRONGBOX` | Trusted Execution Environment (e.g., TrustZone) or StrongBox Secure Element | **No** — raw fingerprint readings, reconstructed maps, minutiae, and biometric templates remain strictly inside isolated memory and encrypted storage. |

### What Unprivileged Applications Cannot Execute or Replace
- **Android (public SDK)**: Does **not** expose `FingerprintSensorProperties` (capacitive vs. optical vs. ultrasonic), raw electrode capacitance matrices, under-display OLED high-brightness illumination (HBM) control, ultrasonic transducer pulses, `IFingerprint`/`ISession.enroll()`, minutiae extractors, or template storage.
- **Repository behavior**: `AndroidPublicBiometricSubsystem` reports `technology = UNKNOWN_OR_UNDISCLOSED`, `disclosedByPlatform = false`, and `exposesMultiSampleEnrollment = false`. It never uses hidden-API reflection, never guesses sensor type from `Build.MODEL`, and never simulates scans. `AdaptiveFingerprintEnrollmentEngine` returns `DELEGATED_TO_OS_SUBSYSTEM` unless a certified, enrollment-capable `TrustedBiometricSubsystem` adapter is registered and reports `exposesMultiSampleEnrollment = true`.
- **Web browsers**: Expose only platform-authenticator availability and cryptographic WebAuthn ceremonies; they never disclose sensor transducer type, acquisition samples, or enrollment progress.
- **No raw data in app storage**: `SensorAcquisitionSample` and `EnrollmentResult` store strictly opaque handle identifiers, quality/coverage metadata, and confirmation IDs — no `byte[]` fields for raw images, waveforms, or templates.

---

## 1. Capacitive Fingerprint Sensor Registration

Implemented by `CapacitiveSensorAdapter` (9 stages).

### Sequential Workflow & Stage Details

| Step | Stage Code | Title | Execution Boundary | Technical Operations |
| :---: | :--- | :--- | :--- | :--- |
| 1 | `CAP_SENSOR_INIT` | Sensor Initialization | `HAL_OR_VENDOR_DRIVER` | Initialize capacitive sensing hardware, bias/activate the micro-capacitor electrode array, and prepare the front-end analog readout. |
| 2 | `CAP_FINGER_DETECTION` | Finger Detection | `HAL_OR_VENDOR_DRIVER` | Detect physical skin contact via low-power wake-on-touch sensing; wake and activate the full sensing element matrix on contact. |
| 3 | `CAP_MEASUREMENT` | Capacitive Measurement | `HAL_OR_VENDOR_DRIVER` | Measure local electrical capacitance variations across the array; skin ridges in contact yield higher capacitance than air-filled valleys. |
| 4 | `CAP_DATA_ACQUISITION` | Fingerprint Data Acquisition | `TEE_OR_STRONGBOX` | Digitize measured capacitance values through integrated ADCs into a discrete representation of the available contact region inside isolated memory. |
| 5 | `CAP_PROCESSING` | Fingerprint Processing | `TEE_OR_STRONGBOX` | Reduce electrical/thermal measurement noise, normalize gain, enhance ridge-and-valley separation, and evaluate acquired sample quality. |
| 6 | `CAP_FEATURE_EXTRACTION` | Feature Extraction | `TEE_OR_STRONGBOX` | Identify ridge endings, ridge bifurcations, local ridge orientations, and related structural descriptors. |
| 7 | `CAP_COVERAGE_ASSESSMENT` | Enrollment Coverage Assessment | `TEE_OR_STRONGBOX` | Evaluate whether sufficient unique ridge area has been collected; identify missing/insufficient regions and request further samples until the trusted subsystem reports completion. |
| 8 | `CAP_TEMPLATE_GENERATION` | Fingerprint Template Generation | `TEE_OR_STRONGBOX` | Fuse accepted feature sets into a compact, non-invertible biometric template inside the trusted biometric subsystem. |
| 9 | `CAP_SECURE_ENROLLMENT` | Secure Enrollment | `TEE_OR_STRONGBOX` | Encrypt and bind the template inside hardware-backed secure storage; confirm registration only after successful storage commit. |

- **Actual Acquisition Mechanism**: A dense 2D array of miniature conductive capacitor plates coupled to integrator/ADC circuits (active or passive capacitive sensing). Conductive dermal/epidermal ridges act as a capacitor plate separated by a thin dielectric coating, whereas valleys introduce an insulating air gap that lowers local capacitance.
- **Processing & Feature Extraction**: Gain/offset calibration and noise filtering remove parasitic capacitance and ESD interference, followed by directional enhancement (e.g., orientation-field filtering), binarization/thinning, and extraction of minutiae (ridge endings and bifurcations) plus ridge-flow features.
- **Quality & Coverage Assessment**: Evaluates contrast, SNR, moisture/electrical interference (`MOISTURE_OR_INTERFERENCE`), partial contact (`INCOMPLETE_ACQUISITION`), and surface residue (`SENSOR_DIRTY`). Because mobile capacitive pads are typically smaller than a full fingertip, multiple offset captures are accumulated until the trusted subsystem confirms sufficient coverage (no fixed scan count is hardcoded).
- **Template Generation & Secure Registration**: Performed exclusively inside the TEE/StrongBox. Templates are sealed with hardware-unique keys; on Android Class 3 sensors, authenticated sessions gate `AndroidKeyStore` keys via `CryptoObject`.

```mermaid
flowchart TD
    A["1. CAP_SENSOR_INIT (HAL/Driver)"] --> B["2. CAP_FINGER_DETECTION (HAL/Driver)"]
    B --> C{"Finger detected?"}
    C -- "No" --> C1["Report FINGER_NOT_DETECTED"] --> B
    C -- "Yes" --> D["3. CAP_MEASUREMENT (HAL/Driver)"]
    D --> E["4. CAP_DATA_ACQUISITION (TEE)"]
    E --> F["5. CAP_PROCESSING (TEE)"]
    F --> G{"Quality acceptable?"}
    G -- "No (moisture / partial / dirty)" --> G1["Request additional sample"] --> B
    G -- "Yes" --> H["6. CAP_FEATURE_EXTRACTION (TEE)"]
    H --> I["7. CAP_COVERAGE_ASSESSMENT (TEE)"]
    I --> J{"Coverage complete?"}
    J -- "No (missing regions)" --> J1["Report INSUFFICIENT_COVERAGE"] --> B
    J -- "Yes" --> K["8. CAP_TEMPLATE_GENERATION (TEE)"]
    K --> L["9. CAP_SECURE_ENROLLMENT (TEE)"]
    L --> M{"Storage confirmed?"}
    M -- "Yes" --> N["Enrollment SUCCESS"]
    M -- "No" --> O["Abort & ENROLLMENT_FAILED"]
```

- **Differences from Other Technologies**: Uses direct electrical capacitance rather than light (optical) or acoustic waves (ultrasonic). Requires no illumination and sits outside the display stack (rear/side/home pad), making it sensitive to conductive moisture/heavy gloves but immune to optical glare.

---

## 2. Optical In-Display Fingerprint Sensor Registration

Implemented by `OpticalInDisplayAdapter` (9 stages).

### Sequential Workflow & Stage Details

| Step | Stage Code | Title | Execution Boundary | Technical Operations |
| :---: | :--- | :--- | :--- | :--- |
| 1 | `OPT_UD_INIT` | Optical Sensor Initialization | `HAL_OR_VENDOR_DRIVER` | Initialize under-display optical imaging hardware (CMOS imager, lens/collimator) and prepare the display sensing region. |
| 2 | `OPT_UD_FINGER_DETECTION` | Finger Detection | `HAL_OR_VENDOR_DRIVER` | Detect finger presence on the designated in-display sensing region (typically via display touch controller / proximity trigger). |
| 3 | `OPT_UD_ILLUMINATION` | Optical Illumination | `HAL_OR_VENDOR_DRIVER` | Activate the supported display illumination mechanism (e.g., localized high-brightness emission) to illuminate the contact area. |
| 4 | `OPT_UD_IMAGE_ACQUISITION` | Optical Image Acquisition | `TEE_OR_STRONGBOX` | Capture fingerprint images of visible ridge-and-valley patterns through the display stack into isolated memory. |
| 5 | `OPT_UD_IMAGE_PROCESSING` | Image Processing | `TEE_OR_STRONGBOX` | Improve image clarity; suppress pixel-grid diffraction noise, optical distortion, and inconsistent illumination. |
| 6 | `OPT_UD_FEATURE_EXTRACTION` | Feature Extraction | `TEE_OR_STRONGBOX` | Extract ridge, minutiae, and texture/anti-spoof characteristics from the processed optical images. |
| 7 | `OPT_UD_COVERAGE_ASSESSMENT` | Enrollment Coverage Assessment | `TEE_OR_STRONGBOX` | Evaluate captured fingerprint regions and collect additional samples when coverage is insufficient. |
| 8 | `OPT_UD_TEMPLATE_GENERATION` | Template Generation | `TEE_OR_STRONGBOX` | Generate the biometric template using the trusted enrollment subsystem. |
| 9 | `OPT_UD_SECURE_ENROLLMENT` | Secure Enrollment | `TEE_OR_STRONGBOX` | Securely register and protect the fingerprint within the device's biometric environment. |

- **Actual Acquisition Mechanism**: Uses display pixels (typically OLED) beneath the cover glass as a localized light source; reflected light passes back through semi-transparent inter-pixel gaps, micro-lenses or a pinhole collimator, and into an under-display CMOS optical sensor.
- **Processing & Feature Extraction**: Includes flat-field/vignetting correction, OLED subpixel-grid/fixed-pattern noise subtraction, geometric distortion correction, illumination normalization, ridge enhancement, and minutiae/local-descriptor extraction (often paired with hardware-level presentation-attack cues).
- **Quality & Coverage Assessment**: Checks for uneven illumination or ambient glare (`ILLUMINATION_INCONSISTENT`), glass smudges (`SENSOR_DIRTY`), motion blur from early lift (`INCOMPLETE_ACQUISITION` / `MOVEMENT_TOO_FAST`), and overall coverage completeness determined by the trusted subsystem.
- **Template Generation & Secure Registration**: Synthesized and sealed exclusively inside the TEE/StrongBox.

```mermaid
flowchart TD
    A["1. OPT_UD_INIT (HAL/Driver)"] --> B["2. OPT_UD_FINGER_DETECTION (HAL/Driver)"]
    B --> C{"Finger detected?"}
    C -- "No" --> C1["Report FINGER_NOT_DETECTED"] --> B
    C -- "Yes" --> D["3. OPT_UD_ILLUMINATION (HAL/Driver)"]
    D --> E["4. OPT_UD_IMAGE_ACQUISITION (TEE)"]
    E --> F["5. OPT_UD_IMAGE_PROCESSING (TEE)"]
    F --> G{"Quality acceptable?"}
    G -- "No (glare / dirty / blur)" --> G1["Request additional sample"] --> B
    G -- "Yes" --> H["6. OPT_UD_FEATURE_EXTRACTION (TEE)"]
    H --> I["7. OPT_UD_COVERAGE_ASSESSMENT (TEE)"]
    I --> J{"Coverage complete?"}
    J -- "No" --> J1["Report INSUFFICIENT_COVERAGE"] --> B
    J -- "Yes" --> K["8. OPT_UD_TEMPLATE_GENERATION (TEE)"]
    K --> L["9. OPT_UD_SECURE_ENROLLMENT (TEE)"]
    L --> M{"Storage confirmed?"}
    M -- "Yes" --> N["Enrollment SUCCESS"]
    M -- "No" --> O["Abort & ENROLLMENT_FAILED"]
```

- **Differences from Other Technologies**: Unlike capacitive and ultrasonic sensors, requires active visible/NIR display illumination through the screen stack. Unlike optical surface sensors, it must compensate for OLED pixel-matrix diffraction and display-stack optics and coordinate directly with the display compositor/HBM driver.

---

## 3. Ultrasonic In-Display Fingerprint Sensor Registration

Implemented by `UltrasonicInDisplayAdapter` (10 stages).

### Sequential Workflow & Stage Details

| Step | Stage Code | Title | Execution Boundary | Technical Operations |
| :---: | :--- | :--- | :--- | :--- |
| 1 | `ULT_UD_INIT` | Ultrasonic Sensor Initialization | `HAL_OR_VENDOR_DRIVER` | Initialize ultrasonic sensing hardware and prepare the piezoelectric/PMUT transducer array. |
| 2 | `ULT_UD_FINGER_DETECTION` | Finger Detection | `HAL_OR_VENDOR_DRIVER` | Detect finger contact within the designated ultrasonic sensing region. |
| 3 | `ULT_UD_SIGNAL_TRANSMISSION` | Ultrasonic Signal Transmission | `HAL_OR_VENDOR_DRIVER` | Generate high-frequency ultrasonic pulses using the sensor's supported transmission mechanism. |
| 4 | `ULT_UD_REFLECTION_ACQUISITION` | Acoustic Reflection Acquisition | `TEE_OR_STRONGBOX` | Receive reflected ultrasonic echoes from the fingerprint interface and detect impedance-driven differences between ridges and valleys. |
| 5 | `ULT_UD_DATA_RECONSTRUCTION` | Fingerprint Data Reconstruction | `TEE_OR_STRONGBOX` | Process raw acoustic echo amplitudes and time-of-flight data to reconstruct the available 2D/3D fingerprint surface characteristics. |
| 6 | `ULT_UD_SIGNAL_PROCESSING` | Signal Processing | `TEE_OR_STRONGBOX` | Reduce acoustic noise and reverberation artifacts; improve reliability of the reconstructed representation. |
| 7 | `ULT_UD_FEATURE_EXTRACTION` | Feature Extraction | `TEE_OR_STRONGBOX` | Extract useful fingerprint characteristics (minutiae, ridge contours, and supported depth/pore cues) from reconstructed data. |
| 8 | `ULT_UD_COVERAGE_ASSESSMENT` | Enrollment Coverage Assessment | `TEE_OR_STRONGBOX` | Evaluate quality and completeness of the collected information and collect additional samples when required. |
| 9 | `ULT_UD_TEMPLATE_GENERATION` | Template Generation | `TEE_OR_STRONGBOX` | Generate the biometric template through the trusted biometric subsystem. |
| 10 | `ULT_UD_SECURE_ENROLLMENT` | Secure Enrollment | `TEE_OR_STRONGBOX` | Store and protect the enrolled biometric information using the device's secure biometric architecture. |

- **Actual Acquisition Mechanism**: A piezoelectric/PMUT transducer array mounted beneath the display emits ultrasonic pulses upward through the display stack and cover glass. Where a skin ridge couples to the glass, acoustic impedance is closer to glass so more energy transmits/absorbs (weaker echo); where an air valley sits, the sharp glass-air impedance mismatch strongly reflects the pulse (stronger echo).
- **Processing & Feature Extraction**: Includes an explicit **reconstruction** step (`ULT_UD_DATA_RECONSTRUCTION`) converting time-gated echo waveforms into a spatial/depth map, followed by acoustic denoising/de-reverberation (`ULT_UD_SIGNAL_PROCESSING`) and feature extraction.
- **Quality & Coverage Assessment**: Detects weak acoustic coupling (`ACOUSTIC_COUPLING_WEAK` — e.g., air gaps, extremely dry skin, or thick/air-gapped screen protectors), movement interruption, and coverage completeness via the trusted subsystem.
- **Template Generation & Secure Registration**: Performed inside the TEE/StrongBox with hardware-sealed storage.

```mermaid
flowchart TD
    A["1. ULT_UD_INIT (HAL/Driver)"] --> B["2. ULT_UD_FINGER_DETECTION (HAL/Driver)"]
    B --> C{"Finger detected?"}
    C -- "No" --> C1["Report FINGER_NOT_DETECTED"] --> B
    C -- "Yes" --> D["3. ULT_UD_SIGNAL_TRANSMISSION (HAL/Driver)"]
    D --> E["4. ULT_UD_REFLECTION_ACQUISITION (TEE)"]
    E --> F["5. ULT_UD_DATA_RECONSTRUCTION (TEE)"]
    F --> G["6. ULT_UD_SIGNAL_PROCESSING (TEE)"]
    G --> H{"Quality acceptable?"}
    H -- "No (weak acoustic coupling / movement)" --> H1["Request additional sample"] --> B
    H -- "Yes" --> I["7. ULT_UD_FEATURE_EXTRACTION (TEE)"]
    I --> J["8. ULT_UD_COVERAGE_ASSESSMENT (TEE)"]
    J --> K{"Coverage complete?"}
    K -- "No" --> K1["Report INSUFFICIENT_COVERAGE"] --> B
    K -- "Yes" --> L["9. ULT_UD_TEMPLATE_GENERATION (TEE)"]
    L --> M["10. ULT_UD_SECURE_ENROLLMENT (TEE)"]
    M --> N{"Storage confirmed?"}
    N -- "Yes" --> O["Enrollment SUCCESS"]
    N -- "No" --> P["Abort & ENROLLMENT_FAILED"]
```

- **Differences from Other Technologies**: Uses active acoustic pulse-echo sensing instead of optical light or capacitance, requires **no** screen illumination flash, adds an explicit acoustic reconstruction stage (10 stages total), tolerates light moisture better than capacitive/optical sensors, and can capture depth-related characteristics, but is sensitive to air-gapped screen protectors.

---

## 4. Optical Surface Fingerprint Sensor Registration

Implemented by `OpticalSurfaceAdapter` (9 stages). Typical of dedicated exposed-platen scanners (e.g., FTIR prism USB/desktop or kiosk readers).

### Sequential Workflow & Stage Details

| Step | Stage Code | Title | Execution Boundary | Technical Operations |
| :---: | :--- | :--- | :--- | :--- |
| 1 | `OPT_SURF_INIT` | Optical Surface Sensor Initialization | `HAL_OR_VENDOR_DRIVER` | Initialize dedicated optical platen hardware, internal LED emitter, and CMOS/CCD imager; calibrate baseline dark/reference level without display involvement. |
| 2 | `OPT_SURF_FINGER_DETECTION` | Finger Contact Detection | `HAL_OR_VENDOR_DRIVER` | Detect direct finger placement and contact stability on the exposed optical platen. |
| 3 | `OPT_SURF_PRISM_ILLUMINATION` | Dedicated Platen Illumination | `HAL_OR_VENDOR_DRIVER` | Activate the integrated internal light source at the prism's critical optical angle (e.g., frustrated total internal reflection). |
| 4 | `OPT_SURF_IMAGE_ACQUISITION` | Surface Image Acquisition | `TEE_OR_STRONGBOX` | Capture high-contrast platen images into protected processing memory. |
| 5 | `OPT_SURF_IMAGE_PROCESSING` | Image Processing | `TEE_OR_STRONGBOX` | Correct trapezoidal/lens prism distortion, suppress latent ghosting and background noise, and assess image quality. |
| 6 | `OPT_SURF_FEATURE_EXTRACTION` | Feature Extraction | `TEE_OR_STRONGBOX` | Extract ridge endings, bifurcations, and orientation fields from the corrected platen image. |
| 7 | `OPT_SURF_COVERAGE_ASSESSMENT` | Enrollment Coverage Assessment | `TEE_OR_STRONGBOX` | Verify sufficient ridge area and cross-sample consistency; collect additional samples if the trusted subsystem indicates incomplete enrollment. |
| 8 | `OPT_SURF_TEMPLATE_GENERATION` | Template Generation | `TEE_OR_STRONGBOX` | Synthesize the biometric template inside the trusted enrollment subsystem or certified scanner module. |
| 9 | `OPT_SURF_SECURE_ENROLLMENT` | Secure Enrollment | `TEE_OR_STRONGBOX` | Store and protect the template inside the trusted environment without exposing raw images to ordinary application storage. |

- **Actual Acquisition Mechanism**: Frustrated Total Internal Reflection (FTIR) — light from an integrated LED strikes a glass prism platen at an angle exceeding the critical angle. Air valleys preserve total internal reflection (bright), while skin ridges contacting the prism frustrate reflection and scatter/absorb light (dark), imaged directly by a CMOS/CCD sensor.
- **Processing & Feature Extraction**: Emphasizes perspective/keystone and lens distortion correction (caused by the angled prism), latent-print/residual subtraction, contrast normalization, and standardized minutiae extraction.
- **Quality & Coverage Assessment**: Checks for latent smudges/debris (`SENSOR_DIRTY`), inconsistent contact contrast from dry skin or edge light leakage (`ILLUMINATION_INCONSISTENT`), and standard quality/area metrics (such as NFIQ-class metrics when provided by a certified scanner SDK).
- **Template Generation & Secure Registration**: Performed in the trusted subsystem or certified on-device match-on-chip/secure module.

```mermaid
flowchart TD
    A["1. OPT_SURF_INIT (HAL/Driver)"] --> B["2. OPT_SURF_FINGER_DETECTION (HAL/Driver)"]
    B --> C{"Finger detected?"}
    C -- "No" --> C1["Report FINGER_NOT_DETECTED"] --> B
    C -- "Yes" --> D["3. OPT_SURF_PRISM_ILLUMINATION (HAL/Driver)"]
    D --> E["4. OPT_SURF_IMAGE_ACQUISITION (TEE)"]
    E --> F["5. OPT_SURF_IMAGE_PROCESSING (TEE)"]
    F --> G{"Quality acceptable?"}
    G -- "No (dirty platen / poor contrast)" --> G1["Request additional sample"] --> B
    G -- "Yes" --> H["6. OPT_SURF_FEATURE_EXTRACTION (TEE)"]
    H --> I["7. OPT_SURF_COVERAGE_ASSESSMENT (TEE)"]
    I --> J{"Coverage complete?"}
    J -- "No" --> J1["Report INSUFFICIENT_COVERAGE"] --> B
    J -- "Yes" --> K["8. OPT_SURF_TEMPLATE_GENERATION (TEE)"]
    K --> L["9. OPT_SURF_SECURE_ENROLLMENT (TEE)"]
    L --> M{"Storage confirmed?"}
    M -- "Yes" --> N["Enrollment SUCCESS"]
    M -- "No" --> O["Abort & ENROLLMENT_FAILED"]
```

- **Differences from Other Technologies**: Uses an exposed prism/platen and integrated LED (no display panel coordination, no OLED pixel-grid diffraction). Typically offers a larger capture platen than smartphone capacitive pads, and is the most common technology available via certified external USB/host SDK adapters.

---

## 5. Other Fingerprint Sensor Technologies

Implemented by `GenericBiometricAdapter` (8 stages). Covers additional hardware modalities such as thermal pyroelectric line-sweep sensors, RF/active-electric subsurface sensors, multispectral optical sensors, or TFT large-area sensors — **without assuming** capacitance, optical imaging, or ultrasonic reflection.

### Sequential Workflow & Stage Details

| Step | Stage Code | Title | Execution Boundary | Technical Operations |
| :---: | :--- | :--- | :--- | :--- |
| 1 | `GEN_SENSOR_INIT` | Native Sensor Initialization | `HAL_OR_VENDOR_DRIVER` | Verify declared sensor technology and non-empty `nativeAcquisitionMethod`; initialize via native driver/certified SDK. |
| 2 | `GEN_FINGER_DETECTION` | Finger Presence Detection | `HAL_OR_VENDOR_DRIVER` | Await finger presence or sweep trigger using the sensor's native detection mechanism. |
| 3 | `GEN_NATIVE_ACQUISITION` | Native Fingerprint Acquisition | `TEE_OR_STRONGBOX` | Acquire fingerprint data using the sensor's declared native physical transducer. |
| 4 | `GEN_PROCESSING_AND_QUALITY` | Native Processing & Quality Assessment | `TEE_OR_STRONGBOX` | Run modality-appropriate preprocessing (e.g., sweep stitching for thermal line sensors, multi-wavelength fusion for multispectral) and quality evaluation. |
| 5 | `GEN_FEATURE_EXTRACTION` | Feature Extraction | `TEE_OR_STRONGBOX` | Extract supported biometric features without assuming capacitive/optical/ultrasonic input format. |
| 6 | `GEN_COVERAGE_ASSESSMENT` | Enrollment Coverage Assessment | `TEE_OR_STRONGBOX` | Evaluate completeness inside the trusted subsystem and collect additional samples as needed. |
| 7 | `GEN_TEMPLATE_GENERATION` | Template Generation | `TEE_OR_STRONGBOX` | Generate the biometric template through the trusted biometric subsystem. |
| 8 | `GEN_SECURE_ENROLLMENT` | Secure Enrollment | `TEE_OR_STRONGBOX` | Store and protect the biometric template inside the trusted environment and confirm. |

- **Actual Acquisition Mechanism**: Defined dynamically by `SensorCapabilityProfile.getNativeAcquisitionMethod()`. If blank or omitted, `GenericBiometricAdapter.supportsProfile` returns `false` and the engine fails cleanly with `UNSUPPORTED_SENSOR_TECHNOLOGY` rather than guessing.
- **Processing, Quality & Registration**: Delegated to the sensor's native trusted subsystem; handles sweep-speed anomalies (`MOVEMENT_TOO_SLOW` / `MOVEMENT_TOO_FAST`) alongside standard quality and coverage codes.

```mermaid
flowchart TD
    A["1. GEN_SENSOR_INIT (HAL/Driver)"] --> B["2. GEN_FINGER_DETECTION (HAL/Driver)"]
    B --> C{"Presence / sweep detected?"}
    C -- "No" --> C1["Report FINGER_NOT_DETECTED"] --> B
    C -- "Yes" --> D["3. GEN_NATIVE_ACQUISITION (TEE)"]
    D --> E["4. GEN_PROCESSING_AND_QUALITY (TEE)"]
    E --> F{"Quality acceptable?"}
    F -- "No (speed / quality)" --> F1["Request additional sample"] --> B
    F -- "Yes" --> G["5. GEN_FEATURE_EXTRACTION (TEE)"]
    G --> H["6. GEN_COVERAGE_ASSESSMENT (TEE)"]
    H --> I{"Coverage complete?"}
    I -- "No" --> I1["Report INSUFFICIENT_COVERAGE"] --> B
    I -- "Yes" --> J["7. GEN_TEMPLATE_GENERATION (TEE)"]
    J --> K["8. GEN_SECURE_ENROLLMENT (TEE)"]
    K --> L{"Storage confirmed?"}
    L -- "Yes" --> M["Enrollment SUCCESS"]
    L -- "No" --> N["Abort & ENROLLMENT_FAILED"]
```

- **Extensibility**: New sensor modalities can either declare `technology = OTHER` with a `nativeAcquisitionMethod` or register a dedicated `FingerprintSensorAdapter` via `AdaptiveFingerprintEnrollmentEngine.registerWorkflow(...)`.

---

## Side-by-Side Comparison

| Dimension | Capacitive | Optical In-Display | Ultrasonic In-Display | Optical Surface | Other Supported |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **Physical Signal** | Electrical capacitance | Reflected visible/NIR light | Ultrasonic acoustic echoes | FTIR prism-reflected light | Native (thermal, RF, multispectral, etc.) |
| **Illumination / Emitter** | Electrode charge excitation | Localized display (OLED HBM) | Piezoelectric / PMUT pulse | Integrated internal LED | Sensor-defined |
| **Display Stack Involvement** | None (separate pad) | Yes (through panel & glass) | Yes (through panel & glass) | None (exposed platen) | Sensor-defined |
| **Stage Count** | 9 | 9 | 10 (includes reconstruction) | 9 | 8 (adaptive) |
| **Primary Quality Risks** | Moisture, ESD, partial pad contact | Glare, smudges, motion blur, uneven light | Weak acoustic coupling, air-gapped protectors | Latent prints/residue, dry skin, prism distortion | Native (e.g., sweep speed) |
| **Fixed Scan Count?** | No (TEE-determined) | No (TEE-determined) | No (TEE-determined) | No (TEE-determined) | No (TEE-determined) |

---

## 6. Adaptive Enrollment Engine

Implemented by `AdaptiveFingerprintEnrollmentEngine`.

```mermaid
flowchart TD
    S["Start: enroll(cancellation, listener)"] --> P["Probe registered TrustedBiometricSubsystems"]
    P --> SEL["Prefer enrollable hardware adapter; else platform subsystem"]
    SEL --> HW{"Hardware present?"}
    HW -- "No" --> F1["FAILED (NO_HARDWARE)"]
    HW -- "Yes" --> AV{"Error blocking enrollment?"}
    AV -- "Yes" --> F2["FAILED (HARDWARE_UNAVAILABLE / SECURITY_UPDATE_REQUIRED)"]
    AV -- "No" --> EXP{"exposesMultiSampleEnrollment?"}
    EXP -- "No (e.g. Android public SDK)" --> DEL["DELEGATED_TO_OS_SUBSYSTEM (UNSUPPORTED_BY_APPLICATION_SANDBOX)"]
    EXP -- "Yes" --> WF["Select FingerprintEnrollmentWorkflow by technology"]
    WF --> FOUND{"Compatible workflow found?"}
    FOUND -- "No" --> F3["UNSUPPORTED (UNSUPPORTED_SENSOR_TECHNOLOGY)"]
    FOUND -- "Yes" --> RUN["Execute workflow against TrustedBiometricSubsystem"]
    RUN --> RES["Emit EnrollmentResult (SUCCESS / INTERRUPTED / FAILED)"]
```

### Android integration

1. `AndroidPublicBiometricSubsystem` queries the fingerprint feature and probes strong and weak biometrics separately. The feature flag alone cannot establish enrollment or reveal which sensor will verify the user. `getBiometricCapabilities()` returns this snapshot to the app. Hardware protection for a key stays unknown until the key exists.
2. If setup is required, the student can open Android Settings from the registration page. The main-frame bridge checks the origin, foreground state and current readiness before opening strong biometric enrollment on API 30+ or Security Settings on older supported devices. Returning from Settings triggers another probe. Opening Settings never confirms registration.
3. `AdaptiveFingerprintEnrollmentEngine.beginVerification` probes immediately before linking a device or signing a challenge. It selects a matching `FingerprintSensorAdapter` for a disclosed sensor. With undisclosed hardware the generic adapter delegates to the platform. A provider can report native format names, resolution in DPI and acquisition method through `SensorCapabilityProfile`. No sample bytes pass through that interface.
4. The adapter passes the profile and placement guidance to a trusted operation. Android decides which eligible Class 3 biometric to use. A weak-only result cannot authorize the key. An inconclusive strength result on older devices allows an attempt only with confirmed enrollment and the same strong cryptographic requirements.
5. `MainActivity` checks hardware enforcement of per-use biometric authentication using `KeyInfo` and requests a `BiometricPrompt` with the matching signature `CryptoObject`. A live request must sign the authenticator data and hashed client data. The app verifies the registration signature locally before saving the credential reference. WebAuthn uses attestation format `none`, so the server receives no remote hardware attestation. The app reports completion after the server accepts registration.
6. For sign-in and attendance the server verifies a signed assertion against its challenge and registered public key. The private key remains in Android Keystore. A previous key without per-use hardware enforcement is ineligible. Students can sign in with a password and register again if the key is invalidated or ineligible.

Android handles non-matching scans inside its own prompt and controls retries. Only a successful authorized signature can finish verification. Terminal failures send a stable error code to the page. Temporary lockout requires waiting, persistent lockout requires unlocking the device, and a security restriction can require an OS update. A canceled or expired request cannot submit a late result.

### Verification on physical devices

For each available sensor, start without an enrolled biometric, open Settings and cancel once. Verify that the app still requires setup. Complete enrollment, return, link the device, then test sign-in and attendance against fresh challenges. Check cancellation, unreadable samples, a non-matching finger, lockout and a changed biometric enrollment. Verify that failed or interrupted attempts never record attendance. Repeat the web flow in Chrome and the installed PWA. The JVM tests cover routing and status handling only. A connected device is required to confirm actual sensor behavior.

See [Android biometric authentication](https://developer.android.com/identity/sign-in/biometric-auth), [Android fingerprint security](https://source.android.com/docs/security/features/authentication/fingerprint-hal) and [Keystore key properties](https://developer.android.com/reference/android/security/keystore/KeyInfo).

---

## 7. Enrollment Quality & Error Handling

| Condition | Error / Quality Code | Engine / Workflow Behavior |
| :--- | :--- | :--- |
| Finger not detected | `FINGER_NOT_DETECTED` | Emits `onAdditionalSampleRequested` and awaits next acquisition without incrementing accepted samples. |
| Incomplete fingerprint acquisition | `INCOMPLETE_ACQUISITION` | Rejects sample, increments `samplesRejectedForQuality`, emits sensor-specific guidance, continues loop. |
| Poor fingerprint quality | `POOR_QUALITY` (incl. `MOISTURE_OR_INTERFERENCE`, `ILLUMINATION_INCONSISTENT`, `ACOUSTIC_COUPLING_WEAK`, `SENSOR_DIRTY`) | Rejects sample using sensor-specific remediation message; never declares success. |
| Insufficient fingerprint coverage | `INSUFFICIENT_COVERAGE` | Reports `missingRegions` and optional `remainingSamplesHint` from the trusted subsystem; continues sampling. |
| Sensor initialization failure | `SENSOR_INITIALIZATION_FAILED` | Terminates immediately with `FAILED`; aborts session if created. |
| Sensor communication failure | `SENSOR_COMMUNICATION_FAILED` | Terminates with `FAILED`; releases session in `finally`. |
| Unsupported sensor technology | `UNSUPPORTED_SENSOR_TECHNOLOGY` | Returns `UNSUPPORTED` before opening any hardware session. |
| OS sandbox restriction | `UNSUPPORTED_BY_APPLICATION_SANDBOX` | Returns `DELEGATED_TO_OS_SUBSYSTEM` without starting or simulating acquisition. |
| Enrollment interruption | `ENROLLMENT_INTERRUPTED` | Triggered via `EnrollmentCancellationSignal` or subsystem cancel; invokes `abortSession` at most once and returns `INTERRUPTED`. |
| Enrollment failure | `ENROLLMENT_FAILED` | Raised on commit failure or when `storedInTrustedEnvironment` is `false`; aborts session and returns `FAILED`. |
