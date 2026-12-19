# Android fingerprint capability checks

The Android bridge reports three independent observations. Hardware uses the
package feature and the public FingerprintManager sensor query. Enrollment uses
hasEnrolledFingerprints only when the sensor is detected. Authentication checks
the native integration, permission, enrollment and general biometric status.
A disposable Android Keystore key checks the same hardware enforcement policy
used for account keys. The probe removes the key and caches the result briefly.
A general AndroidX strong or weak result does not identify a fingerprint.

An available fingerprint-only mode means the app can attempt the public
FingerprintManager CryptoObject flow. It does not prove that the sensor meets
the fingerprint's strength or that a user has authenticated. Android enforces
the per-operation key policy at signing time. The app requires a
hardware-enforced, strong biometric key and verifies the returned signature.
A fingerprint request never falls back to face, device credentials or WebAuthn.
General device verification remains available as a separately named option
where supported. Browser APIs do not expose fingerprint modality.

Sensor technology and location remain unknown. The public APIs do not reveal
whether the sensor is optical, capacitive, ultrasonic, side-mounted, rear-mounted
or under the display. No biometric samples, templates or owner identifiers are
read by the application. The diagnostics disclose capability states and the last
prompt result in the running app process.

## Verification

From apps/android_app, run:

    gradle assembleDebug assembleRelease testDebugUnitTest lintDebug lintRelease verifyFingerprintCapabilities
    gradle assembleDebugAndroidTest

Install the debug APK and Android test APK on an authorized test device. The
read-only probe can be run with:

    adb shell am instrument -w com.school.attendance.test/com.school.attendance.biometrics.FingerprintProbeInstrumentation

For a real fingerprint-authorized signature check, run the probe with
`-e authenticate true`. It creates and removes a disposable key using the
production hardware policy and requires an actual fingerprint match. It
returns a failure if that policy is unavailable. The test does not establish a
server session. Test account sign-in separately through the app and verify the
selected account and server session.

Test with no sensor, no enrolled fingerprint, an enrolled fingerprint, a
cancelled or rejected scan, lockout, and multiple biometric modalities where
devices are available. Record the model, Android version and observed result
without recording biometric data. Physical sensor technologies require
independent device evidence.

## Validation limits

The debug APK and instrumentation APK were installed on an isolated Android
API 36 emulator. Before enrollment, the probe reported hardware available,
fingerprint not enrolled, and fingerprint authentication unavailable. After
enrolling a synthetic emulator fingerprint through Android Settings, it
reported hardware available and fingerprint enrolled. The production hardware
key policy rejected the emulator key in both enrolled emulator tests, so
fingerprint-only authentication remained unavailable. The earlier direct
signature probe also rejected that key. No physical Android device was
connected. Physical fingerprint authentication, sensor technology coverage
and a production-signed APK update remain unverified.
The existing downloadable APK has not been replaced with a debug-signed build.

The opt-in probe now creates and checks its disposable key through the same
`AndroidBiometricKeyPolicy` used for account enrollment. The latest local
Android build, lint, unit and capability checks passed. The authentication
regression run passed 36 PHP tests and 31 device-capability JavaScript tests.
These software checks do not establish physical fingerprint authentication.

## Implementation report

1. The earlier detection combined sensor presence, enrollment and general biometric availability.
2. General biometric results can include non-fingerprint modalities and cannot establish fingerprint-only support.
3. Hardware detection uses Android's fingerprint feature and public sensor query, preserving unknown and error states.
4. Enrollment is checked separately with `hasEnrolledFingerprints` when the sensor is detected.
5. Fingerprint-only authentication uses a fingerprint-specific cryptographic operation and the production hardware-backed key policy. A capability result alone is not an authentication success.
6. The native bridge delegates to a shared fingerprint verifier. Cancellation, lockout and unrecognized scans remain distinct from successful signatures.
7. Emulator checks covered hardware present with and without enrollment. General biometrics were available after enrollment, while the hardware key policy rejected fingerprint-only sign-in.
8. Physical-device verification remains outstanding. No physical phone was connected.
9. Debug and release builds, Android test APK, unit tests, lint and capability checks passed. Debug and test APKs were installed on the isolated emulator. The downloadable production APK was not replaced with a debug-signed build.
10. Sensor technology and location are not exposed by the public APIs. Physical sensor coverage, successful real fingerprint authentication and a production-signed release still require an authorized device and release signing credentials.

The optional authentication instrumentation uses the same verifier as the app and a debug-only foreground test activity. It checks a disposable signature and never establishes an account session. The default probe also verifies that an unenrolled sensor is rejected before a prompt is launched.
