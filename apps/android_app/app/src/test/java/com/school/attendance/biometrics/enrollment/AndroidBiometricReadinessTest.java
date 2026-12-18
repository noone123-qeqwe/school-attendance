package com.school.attendance.biometrics.enrollment;

import androidx.biometric.BiometricManager;
import androidx.biometric.BiometricPrompt;

/** Exercises the public Android status mapping without a connected scanner. */
public final class AndroidBiometricReadinessTest {
    public static void main(String[] args) {
        int success = BiometricManager.BIOMETRIC_SUCCESS;
        int missing = BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE;
        int none = BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED;
        check(success, success, null);
        check(missing, missing, EnrollmentErrorCode.NO_HARDWARE);
        check(missing, success, EnrollmentErrorCode.STRONG_BIOMETRIC_REQUIRED);
        check(none, success, EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED);
        check(none, none, EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED);
        check(BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE, success, EnrollmentErrorCode.HARDWARE_UNAVAILABLE);
        check(BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED, success, EnrollmentErrorCode.SECURITY_UPDATE_REQUIRED);
        check(BiometricManager.BIOMETRIC_STATUS_UNKNOWN, success, null);
        check(BiometricManager.BIOMETRIC_STATUS_UNKNOWN, BiometricManager.BIOMETRIC_STATUS_UNKNOWN,
                EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED);
        prompt(BiometricPrompt.ERROR_UNABLE_TO_PROCESS, EnrollmentErrorCode.POOR_QUALITY);
        prompt(BiometricPrompt.ERROR_LOCKOUT, EnrollmentErrorCode.LOCKOUT);
        prompt(BiometricPrompt.ERROR_LOCKOUT_PERMANENT, EnrollmentErrorCode.LOCKOUT_PERMANENT);
        prompt(BiometricPrompt.ERROR_NO_BIOMETRICS, EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED);
        prompt(BiometricPrompt.ERROR_TIMEOUT, EnrollmentErrorCode.TIMEOUT);

        SensorCapabilityProfile fingerprintReady = AndroidPublicBiometricSubsystem.describeCapabilities(
                true, true, true, true, true, true, success, success);
        if (!fingerprintReady.isFingerprintHardwareKnown() || !fingerprintReady.isFingerprintHardwarePresent()
                || !fingerprintReady.isFingerprintEnrollmentKnown() || !fingerprintReady.hasEnrolledFingerprints()
                || !fingerprintReady.supportsFingerprintOnlyAuthentication()) {
            throw new AssertionError(fingerprintReady.toJsonString());
        }
        SensorCapabilityProfile fingerprintUnenrolled = AndroidPublicBiometricSubsystem.describeCapabilities(
                true, true, true, true, false, true, success, success);
        if (!fingerprintUnenrolled.isFingerprintHardwarePresent() || !fingerprintUnenrolled.isFingerprintEnrollmentKnown()
                || fingerprintUnenrolled.hasEnrolledFingerprints()) {
            throw new AssertionError(fingerprintUnenrolled.toJsonString());
        }
        SensorCapabilityProfile fingerprintUnknown = AndroidPublicBiometricSubsystem.describeCapabilities(
                true, true, true, false, false, true, success, success);
        if (!fingerprintUnknown.isFingerprintHardwarePresent() || fingerprintUnknown.isFingerprintEnrollmentKnown()) {
            throw new AssertionError(fingerprintUnknown.toJsonString());
        }
        SensorCapabilityProfile faceOnly = AndroidPublicBiometricSubsystem.describeCapabilities(
                false, true, false, true, false, false, success, success);
        if (!faceOnly.isHardwarePresent() || !faceOnly.isFingerprintHardwareKnown()
                || faceOnly.isFingerprintHardwarePresent() || faceOnly.supportsFingerprintOnlyAuthentication()) {
            throw new AssertionError(faceOnly.toJsonString());
        }
        fingerprint(AndroidPublicBiometricSubsystem.mapFingerprintError(
                android.hardware.fingerprint.FingerprintManager.FINGERPRINT_ERROR_NO_FINGERPRINTS),
                EnrollmentErrorCode.FINGERPRINT_NOT_ENROLLED);
        fingerprint(AndroidPublicBiometricSubsystem.mapFingerprintError(
                android.hardware.fingerprint.FingerprintManager.FINGERPRINT_ERROR_HW_NOT_PRESENT),
                EnrollmentErrorCode.FINGERPRINT_NO_HARDWARE);
        fingerprint(AndroidPublicBiometricSubsystem.mapFingerprintError(
                android.hardware.fingerprint.FingerprintManager.FINGERPRINT_ERROR_LOCKOUT),
                EnrollmentErrorCode.LOCKOUT);
        System.out.println("PASS: Android readiness and prompt errors.");
    }

    private static void check(int strong, int weak, EnrollmentErrorCode expected) {
        SensorCapabilityProfile profile = AndroidPublicBiometricSubsystem.describeCapabilities(false, strong, weak);
        if (profile.getAvailabilityError() != expected || profile.isDisclosedByPlatform()
                || profile.getTechnology() != FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED
                || profile.getResolutionDpi() != null || !profile.getSupportedFormats().isEmpty()
                || profile.exposesRawAcquisition() || profile.exposesMultiSampleEnrollment()) {
            throw new AssertionError(profile.toJsonString());
        }
    }

    private static void prompt(int status, EnrollmentErrorCode expected) {
        if (AndroidPublicBiometricSubsystem.mapBiometricPromptError(status) != expected) {
            throw new AssertionError("Unexpected prompt classification for " + status);
        }
    }

    private static void fingerprint(EnrollmentErrorCode actual, EnrollmentErrorCode expected) {
        if (actual != expected) throw new AssertionError("Unexpected fingerprint error classification: " + actual);
    }
}
