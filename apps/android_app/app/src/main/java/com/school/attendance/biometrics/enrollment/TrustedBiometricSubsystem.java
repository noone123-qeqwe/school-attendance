package com.school.attendance.biometrics.enrollment;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.Objects;

/**
 * Abstraction over a trusted biometric execution environment (OS Biometrics HAL/TEE, StrongBox, or
 * a certified external vendor hardware SDK).
 *
 * <p>Implementations must interact with genuine hardware and never fabricate fingerprint readings
 * or persist raw biometric data or templates in ordinary application storage.
 */
public interface TrustedBiometricSubsystem {

    SensorCapabilityProfile probeCapabilities();

    SessionHandle beginEnrollmentSession(
            FingerprintSensorTechnology technology,
            EnrollmentCancellationSignal cancellation) throws BiometricSubsystemException;

    AcquisitionOutcome acquireNextSample(
            SessionHandle session,
            EnrollmentCancellationSignal cancellation) throws BiometricSubsystemException;

    QualityAssessment evaluateSampleQuality(
            SessionHandle session,
            SensorAcquisitionSample sample) throws BiometricSubsystemException;

    CoverageAssessment evaluateEnrollmentCoverage(
            SessionHandle session) throws BiometricSubsystemException;

    EnrollmentConfirmation commitEnrollmentInTrustedEnvironment(
            SessionHandle session) throws BiometricSubsystemException;

    void abortSession(SessionHandle session);

    /** Opaque reference to an active enrollment session inside the trusted subsystem. */
    final class SessionHandle {
        private final String sessionId;
        private final FingerprintSensorTechnology technology;

        public SessionHandle(String sessionId, FingerprintSensorTechnology technology) {
            this.sessionId = Objects.requireNonNull(sessionId, "sessionId");
            this.technology = Objects.requireNonNull(technology, "technology");
        }

        public String getSessionId() {
            return sessionId;
        }

        public FingerprintSensorTechnology getTechnology() {
            return technology;
        }
    }

    /** Result of waiting for a single hardware acquisition cycle. */
    final class AcquisitionOutcome {
        public enum Type {
            SAMPLE,
            NO_FINGER_DETECTED,
            COMPLETED_BY_HARDWARE
        }

        private final Type type;
        private final SensorAcquisitionSample sample;
        private final String diagnosticMessage;

        private AcquisitionOutcome(Type type, SensorAcquisitionSample sample, String diagnosticMessage) {
            this.type = Objects.requireNonNull(type, "type");
            this.sample = sample;
            this.diagnosticMessage = diagnosticMessage;
        }

        public static AcquisitionOutcome sample(SensorAcquisitionSample sample) {
            return new AcquisitionOutcome(Type.SAMPLE, Objects.requireNonNull(sample, "sample"), null);
        }

        public static AcquisitionOutcome noFingerDetected(String message) {
            return new AcquisitionOutcome(Type.NO_FINGER_DETECTED, null, message);
        }

        public static AcquisitionOutcome completedByHardware(SensorAcquisitionSample finalSample) {
            return new AcquisitionOutcome(Type.COMPLETED_BY_HARDWARE, finalSample, null);
        }

        public Type getType() {
            return type;
        }

        public SensorAcquisitionSample getSample() {
            return sample;
        }

        public String getDiagnosticMessage() {
            return diagnosticMessage;
        }
    }

    /** Hardware/subsystem quality decision for a captured sample. */
    final class QualityAssessment {
        private final boolean accepted;
        private final EnrollmentQualityCode qualityCode;
        private final Integer qualityScore0To100;
        private final String reason;

        public QualityAssessment(
                boolean accepted,
                EnrollmentQualityCode qualityCode,
                Integer qualityScore0To100,
                String reason) {
            this.accepted = accepted;
            this.qualityCode = Objects.requireNonNull(qualityCode, "qualityCode");
            this.qualityScore0To100 = qualityScore0To100;
            this.reason = reason;
        }

        public boolean isAccepted() {
            return accepted;
        }

        public EnrollmentQualityCode getQualityCode() {
            return qualityCode;
        }

        public Integer getQualityScore0To100() {
            return qualityScore0To100;
        }

        public String getReason() {
            return reason;
        }
    }

    /** Hardware/TEE coverage evaluation; completion is decided exclusively by the trusted subsystem. */
    final class CoverageAssessment {
        private final boolean complete;
        private final Integer coveragePercent;
        private final Integer remainingSamplesHint;
        private final List<String> missingRegions;

        public CoverageAssessment(
                boolean complete,
                Integer coveragePercent,
                Integer remainingSamplesHint,
                List<String> missingRegions) {
            this.complete = complete;
            this.coveragePercent = coveragePercent;
            this.remainingSamplesHint = remainingSamplesHint;
            this.missingRegions = Collections.unmodifiableList(new ArrayList<>(
                    missingRegions != null ? missingRegions : Collections.<String>emptyList()));
        }

        public boolean isComplete() {
            return complete;
        }

        public Integer getCoveragePercent() {
            return coveragePercent;
        }

        public Integer getRemainingSamplesHint() {
            return remainingSamplesHint;
        }

        public List<String> getMissingRegions() {
            return missingRegions;
        }
    }

    /** Opaque confirmation returned after template generation and secure storage inside TEE/SE. */
    final class EnrollmentConfirmation {
        private final String confirmationId;
        private final boolean storedInTrustedEnvironment;
        private final String storageDomain;

        public EnrollmentConfirmation(
                String confirmationId,
                boolean storedInTrustedEnvironment,
                String storageDomain) {
            this.confirmationId = Objects.requireNonNull(confirmationId, "confirmationId");
            this.storedInTrustedEnvironment = storedInTrustedEnvironment;
            this.storageDomain = storageDomain;
        }

        public String getConfirmationId() {
            return confirmationId;
        }

        public boolean isStoredInTrustedEnvironment() {
            return storedInTrustedEnvironment;
        }

        public String getStorageDomain() {
            return storageDomain;
        }
    }
}
