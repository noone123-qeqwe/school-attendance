package com.school.attendance.biometrics.enrollment;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.Objects;

/**
 * Immutable outcome of an adaptive fingerprint enrollment run.
 */
public final class EnrollmentResult {

    public enum Status {
        SUCCESS,
        DELEGATED_TO_OS_SUBSYSTEM,
        INTERRUPTED,
        UNSUPPORTED,
        FAILED
    }

    private final Status status;
    private final SensorCapabilityProfile capabilityProfile;
    private final FingerprintEnrollmentWorkflow workflow;
    private final String confirmationId;
    private final String storageDomain;
    private final EnrollmentErrorCode errorCode;
    private final String message;
    private final int samplesAccepted;
    private final int samplesRejectedForQuality;
    private final List<String> executedStageCodes;

    private EnrollmentResult(
            Status status,
            SensorCapabilityProfile capabilityProfile,
            FingerprintEnrollmentWorkflow workflow,
            String confirmationId,
            String storageDomain,
            EnrollmentErrorCode errorCode,
            String message,
            int samplesAccepted,
            int samplesRejectedForQuality,
            List<String> executedStageCodes) {
        this.status = Objects.requireNonNull(status, "status");
        this.capabilityProfile = capabilityProfile;
        this.workflow = workflow;
        this.confirmationId = confirmationId;
        this.storageDomain = storageDomain;
        this.errorCode = errorCode;
        this.message = message;
        this.samplesAccepted = samplesAccepted;
        this.samplesRejectedForQuality = samplesRejectedForQuality;
        this.executedStageCodes = Collections.unmodifiableList(new ArrayList<>(
                executedStageCodes != null ? executedStageCodes : Collections.<String>emptyList()));
    }

    public static EnrollmentResult success(
            SensorCapabilityProfile profile,
            FingerprintEnrollmentWorkflow workflow,
            TrustedBiometricSubsystem.EnrollmentConfirmation confirmation,
            int samplesAccepted,
            int samplesRejectedForQuality,
            List<String> executedStageCodes) {
        return new EnrollmentResult(
                Status.SUCCESS,
                profile,
                workflow,
                confirmation.getConfirmationId(),
                confirmation.getStorageDomain(),
                null,
                "Fingerprint enrolled and confirmed by the trusted biometric subsystem.",
                samplesAccepted,
                samplesRejectedForQuality,
                executedStageCodes);
    }

    public static EnrollmentResult delegatedToOsSubsystem(
            SensorCapabilityProfile profile,
            FingerprintEnrollmentWorkflow workflow,
            EnrollmentErrorCode errorCode,
            String message) {
        return new EnrollmentResult(
                Status.DELEGATED_TO_OS_SUBSYSTEM,
                profile,
                workflow,
                null,
                null,
                errorCode,
                message,
                0,
                0,
                Collections.<String>emptyList());
    }

    public static EnrollmentResult interrupted(
            SensorCapabilityProfile profile,
            FingerprintEnrollmentWorkflow workflow,
            String message,
            int samplesAccepted,
            int samplesRejectedForQuality,
            List<String> executedStageCodes) {
        return new EnrollmentResult(
                Status.INTERRUPTED,
                profile,
                workflow,
                null,
                null,
                EnrollmentErrorCode.ENROLLMENT_INTERRUPTED,
                message,
                samplesAccepted,
                samplesRejectedForQuality,
                executedStageCodes);
    }

    public static EnrollmentResult unsupported(
            SensorCapabilityProfile profile,
            EnrollmentErrorCode errorCode,
            String message) {
        return new EnrollmentResult(
                Status.UNSUPPORTED,
                profile,
                null,
                null,
                null,
                errorCode,
                message,
                0,
                0,
                Collections.<String>emptyList());
    }

    public static EnrollmentResult failed(
            SensorCapabilityProfile profile,
            FingerprintEnrollmentWorkflow workflow,
            EnrollmentErrorCode errorCode,
            String message,
            int samplesAccepted,
            int samplesRejectedForQuality,
            List<String> executedStageCodes) {
        return new EnrollmentResult(
                Status.FAILED,
                profile,
                workflow,
                null,
                null,
                Objects.requireNonNull(errorCode, "errorCode"),
                message,
                samplesAccepted,
                samplesRejectedForQuality,
                executedStageCodes);
    }

    public Status getStatus() { return status; }
    public SensorCapabilityProfile getCapabilityProfile() { return capabilityProfile; }
    public FingerprintEnrollmentWorkflow getWorkflow() { return workflow; }
    public String getConfirmationId() { return confirmationId; }
    public String getStorageDomain() { return storageDomain; }
    public EnrollmentErrorCode getErrorCode() { return errorCode; }
    public String getMessage() { return message; }
    public int getSamplesAccepted() { return samplesAccepted; }
    public int getSamplesRejectedForQuality() { return samplesRejectedForQuality; }
    public List<String> getExecutedStageCodes() { return executedStageCodes; }
}
