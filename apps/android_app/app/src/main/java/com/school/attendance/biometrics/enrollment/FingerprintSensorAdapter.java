package com.school.attendance.biometrics.enrollment;

/** An adapter may start a trusted operation. Only the subsystem can authorize key use. */
public interface FingerprintSensorAdapter extends FingerprintEnrollmentWorkflow {
    String verificationGuidance();

    /** The supplied operation owns the device key, challenge, cancellation and result callback. */
    @FunctionalInterface
    interface TrustedVerification {
        void start(TrustedBiometricSubsystem subsystem, SensorCapabilityProfile profile, String guidance)
                throws BiometricSubsystemException;
    }

    default void beginVerification(TrustedBiometricSubsystem subsystem, SensorCapabilityProfile profile,
                                   TrustedVerification operation)
            throws BiometricSubsystemException {
        if (!supportsProfile(profile)) {
            throw new BiometricSubsystemException(EnrollmentErrorCode.UNSUPPORTED_SENSOR_TECHNOLOGY,
                    "This sensor cannot perform the requested verification.");
        }
        operation.start(subsystem, profile, verificationGuidance());
    }
}
