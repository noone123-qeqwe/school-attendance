# Standalone fingerprint diagnostic

The `fingerprint-diagnostic` module builds a debug-only, offline application.
Its package is `com.school.attendance.diagnostic`, version `1.0.0` (code `1`).
It uses the local Android debug signing key. The attendance application uses a
different package ID, so installing this diagnostic does not replace its data.
The diagnostic requests only biometric permissions and has no network access.

Build from `apps/android_app` with `gradle :fingerprint-diagnostic:assembleDebug :fingerprint-diagnostic:lintDebug`.
The APK is written to `fingerprint-diagnostic/build/outputs/apk/debug/`.
Verify its signature with `apksigner verify --verbose --print-certs`.

Open Fingerprint Diagnostic and review the separate feature, sensor, enrollment,
and AndroidX strong and weak results. General strong authentication opens a
BiometricPrompt and can use any eligible modality. The fingerprint-only test
uses a fingerprint-specific signing request with the production key policy.
It verifies a temporary signature and deletes its own temporary key after the
test. It never enrolls, removes, or reads fingerprint templates. Use Copy report
to export the results, or inspect the `AttendanceBioProbe` logcat tag.

The earlier ADB installation returned `INSTALL_FAILED_USER_RESTRICTED: Install canceled by user`.
The standalone APK is intended for manual installation. No existing attendance
app was uninstalled or cleared. Physical authentication results remain pending
until the device owner runs the tests.
