package com.school.attendance.biometrics.enrollment;

/**
 * Standardized error codes for fingerprint enrollment and capability probing.
 */
public enum EnrollmentErrorCode {
    FINGER_NOT_DETECTED(true),
    INCOMPLETE_ACQUISITION(true),
    POOR_QUALITY(true),
    INSUFFICIENT_COVERAGE(true),
    SENSOR_INITIALIZATION_FAILED(false),
    SENSOR_COMMUNICATION_FAILED(true),
    UNSUPPORTED_SENSOR_TECHNOLOGY(false),
    UNSUPPORTED_BY_APPLICATION_SANDBOX(false),
    FINGERPRINT_AUTHENTICATION_UNSUPPORTED(false),
    FINGERPRINT_NO_HARDWARE(false),
    FINGERPRINT_NOT_ENROLLED(false),
    STRONG_BIOMETRIC_REQUIRED(false),
    FINGERPRINT_STRONG_BIOMETRIC_REQUIRED(false),
    ENROLLMENT_INTERRUPTED(true),
    ENROLLMENT_FAILED(true),
    NO_HARDWARE(false),
    BIOMETRICS_NOT_ENROLLED(false),
    HARDWARE_UNAVAILABLE(true),
    SECURITY_UPDATE_REQUIRED(false),
    LOCKOUT(true),
    LOCKOUT_PERMANENT(false),
    STORAGE_FULL(false),
    TIMEOUT(true);

    private final boolean potentiallyRetryable;

    EnrollmentErrorCode(boolean potentiallyRetryable) {
        this.potentiallyRetryable = potentiallyRetryable;
    }

    public boolean isPotentiallyRetryable() {
        return potentiallyRetryable;
    }
}
