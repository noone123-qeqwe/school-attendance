# POCO X7 Pro fingerprint diagnostic

The standalone debug diagnostic `com.school.attendance.diagnostic` version
`1.0.0` was installed manually on the POCO X7 Pro. The installed APK SHA-256
matched `f349999fd6d40c8b293c144d23c6a617d26d10246885d76d1b12edf0a79c7072`.
The device reported model `2412DPC0AG`, product `rodin_global`, Android 16,
API 36. Results below were read from the app's `AttendanceBioProbe` logcat
entries on the physical device on 2026-12-19.

## Hardware and enrollment

| Check | Observed result |
| --- | --- |
| `PackageManager.FEATURE_FINGERPRINT` | `true` |
| `FingerprintManager` service | present |
| `isHardwareDetected()` | `true` |
| `hasEnrolledFingerprints()` | `true` |
| Sensor technology and location | unknown, not exposed by the public API |

## Authentication capability

| Check | Observed result |
| --- | --- |
| AndroidX `canAuthenticate(BIOMETRIC_STRONG)` | `0 (SUCCESS)` |
| AndroidX `canAuthenticate(BIOMETRIC_WEAK)` | `0 (SUCCESS)` |
| Production key policy | `YES` |
| Fingerprint-specific diagnostic | `available`, mode `fingerprint-only` |

The AndroidX results describe security strength. They do not identify the
modality used by a general prompt.

## Actual authentication results

- The fingerprint-specific `FingerprintManager` signing request completed.
  The temporary signature verified, with `failedMatches=0`.
- AndroidX `BiometricPrompt` with `BIOMETRIC_STRONG` and no device credential
  succeeded with `authenticationType=2` and `failedMatches=0`. This is a
  biometric result and does not identify the modality.
- Both tests were repeated successfully in the device log. No enrollment was
  changed. The diagnostic deletes its own temporary signing key after each test.

These results verify the standalone diagnostic on this phone. They do not
establish an attendance account session or prove production sign-in end to end.
The previous ADB installation attempt returned
`INSTALL_FAILED_USER_RESTRICTED: Install canceled by user`; installation was
subsequently completed manually.
