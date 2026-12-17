package com.school.attendance.biometrics.enrollment;

import java.util.List;

/**
 * Contract for a sensor-technology-specific fingerprint enrollment workflow.
 */
public interface FingerprintEnrollmentWorkflow {

    FingerprintSensorTechnology getTechnology();

    String getAcquisitionMechanismSummary();

    List<EnrollmentStageSpec> getStages();

    boolean supportsProfile(SensorCapabilityProfile profile);

    EnrollmentResult execute(
            SensorCapabilityProfile profile,
            TrustedBiometricSubsystem subsystem,
            EnrollmentCancellationSignal cancellation,
            EnrollmentProgressListener listener);
}
