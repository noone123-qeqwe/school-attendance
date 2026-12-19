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

The Android API 36 emulator reported a detected sensor and an enrolled
fingerprint. The production hardware-enforcement policy rejected the emulator
key, so the fingerprint-authorized signature check did not pass. No physical
Android device was connected. Physical fingerprint authentication, sensor
technology coverage and a production-signed APK update remain unverified.
The existing downloadable APK has not been replaced with a debug-signed build.
