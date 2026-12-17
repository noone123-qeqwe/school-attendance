package com.school.attendance.biometrics.enrollment;

import java.util.Objects;

/**
 * Checked exception raised when a {@link TrustedBiometricSubsystem} cannot start, acquire from,
 * communicate with, or finalize a fingerprint enrollment session.
 */
public final class BiometricSubsystemException extends Exception {
    private final EnrollmentErrorCode errorCode;
    private final boolean retryable;

    public BiometricSubsystemException(EnrollmentErrorCode errorCode, String message) {
        this(errorCode, message, errorCode != null && errorCode.isPotentiallyRetryable(), null);
    }

    public BiometricSubsystemException(EnrollmentErrorCode errorCode, String message, boolean retryable, Throwable cause) {
        super(message, cause);
        this.errorCode = Objects.requireNonNull(errorCode, "errorCode");
        this.retryable = retryable;
    }

    public EnrollmentErrorCode getErrorCode() {
        return errorCode;
    }

    public boolean isRetryable() {
        return retryable;
    }
}
