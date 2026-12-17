package com.school.attendance.biometrics.enrollment;

import java.util.List;

/**
 * Listener receiving lifecycle events from {@link AdaptiveFingerprintEnrollmentEngine}.
 */
public interface EnrollmentProgressListener {

    default void onWorkflowSelected(SensorCapabilityProfile profile, FingerprintEnrollmentWorkflow workflow) {}

    default void onStageEntered(EnrollmentStageSpec stage) {}

    default void onSampleAccepted(
            SensorAcquisitionSample sample,
            TrustedBiometricSubsystem.CoverageAssessment coverage) {}

    default void onAdditionalSampleRequested(
            EnrollmentErrorCode reasonCode,
            EnrollmentQualityCode qualityCode,
            String remediationMessage,
            List<String> missingRegions,
            Integer remainingSamplesHint) {}

    default void onDelegatedToTrustedSubsystem(SensorCapabilityProfile profile, String reason) {}

    default void onCompleted(EnrollmentResult result) {}
}
