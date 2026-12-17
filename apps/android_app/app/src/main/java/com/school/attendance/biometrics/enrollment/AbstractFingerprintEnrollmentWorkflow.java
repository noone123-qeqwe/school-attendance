package com.school.attendance.biometrics.enrollment;

import java.util.ArrayList;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Base orchestration for sensor-specific fingerprint enrollment workflows.
 *
 * <p>Notice there is intentionally no hardcoded scan count: sample collection continues until the
 * {@link TrustedBiometricSubsystem} confirms sufficient coverage or signals hardware completion,
 * an error occurs, or the session is canceled.
 */
public abstract class AbstractFingerprintEnrollmentWorkflow implements FingerprintSensorAdapter {

    protected abstract String getInitializationStageCode();

    protected abstract List<String> getAcquisitionStageCodes();

    protected abstract List<String> getProcessingStageCodes();

    protected abstract String getCoverageStageCode();

    protected abstract List<String> getFinalizationStageCodes();

    protected abstract QualityInterpretation interpretQuality(
            SensorAcquisitionSample sample,
            TrustedBiometricSubsystem.QualityAssessment assessment);

    protected String getNoFingerDetectedMessage() {
        return "No finger contact detected on the sensing region. Place a finger squarely on the sensor.";
    }

    protected String getInsufficientCoverageMessage(List<String> missingRegions) {
        if (missingRegions != null && !missingRegions.isEmpty()) {
            return "Additional fingerprint coverage is required for regions: " + String.join(", ", missingRegions) + ".";
        }
        return "Additional fingerprint coverage is required. Reposition the finger slightly and present again.";
    }

    @Override
    public boolean supportsProfile(SensorCapabilityProfile profile) {
        return profile != null && profile.getTechnology() == getTechnology();
    }

    @Override
    public final EnrollmentResult execute(
            SensorCapabilityProfile profile,
            TrustedBiometricSubsystem subsystem,
            EnrollmentCancellationSignal cancellation,
            EnrollmentProgressListener listener) {
        EnrollmentCancellationSignal signal = cancellation != null ? cancellation : new EnrollmentCancellationSignal();
        EnrollmentProgressListener sink = listener != null ? listener : new EnrollmentProgressListener() {};

        Map<String, EnrollmentStageSpec> stagesByCode = indexStages(getStages());
        List<String> executed = new ArrayList<>();
        int accepted = 0;
        int rejected = 0;
        TrustedBiometricSubsystem.SessionHandle session = null;
        final AtomicBoolean sessionAborted = new AtomicBoolean(false);
        boolean committed = false;

        try {
            if (!supportsProfile(profile) || !profile.isDisclosedByPlatform() || !profile.exposesMultiSampleEnrollment()) {
                return EnrollmentResult.unsupported(
                        profile,
                        EnrollmentErrorCode.UNSUPPORTED_SENSOR_TECHNOLOGY,
                        "Workflow " + getClass().getSimpleName() + " does not match sensor technology "
                                + (profile != null ? profile.getTechnology() : "null") + ".");
            }

            signal.throwIfCanceled();
            enterStage(stagesByCode, getInitializationStageCode(), executed, sink);
            session = subsystem.beginEnrollmentSession(profile.getTechnology(), signal);
            if (session == null || session.getTechnology() != profile.getTechnology()) {
                throw new BiometricSubsystemException(
                        EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED,
                        "Trusted biometric subsystem could not initialize the selected sensor.",
                        false,
                        null);
            }

            final TrustedBiometricSubsystem.SessionHandle activeSession = session;
            signal.setOnCancelListener(() -> {
                if (sessionAborted.compareAndSet(false, true)) {
                    try {
                        subsystem.abortSession(activeSession);
                    } catch (RuntimeException ignored) {
                        // Best-effort hardware session cancellation.
                    }
                }
            });

            boolean coverageComplete = false;
            while (!coverageComplete) {
                signal.throwIfCanceled();

                for (String code : getAcquisitionStageCodes()) {
                    signal.throwIfCanceled();
                    enterStage(stagesByCode, code, executed, sink);
                }

                TrustedBiometricSubsystem.AcquisitionOutcome outcome =
                        subsystem.acquireNextSample(session, signal);
                if (outcome == null) {
                    throw new BiometricSubsystemException(
                            EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED,
                            "Trusted biometric subsystem returned no acquisition outcome.",
                            true,
                            null);
                }

                if (outcome.getType() == TrustedBiometricSubsystem.AcquisitionOutcome.Type.NO_FINGER_DETECTED) {
                    String msg = outcome.getDiagnosticMessage() != null
                            ? outcome.getDiagnosticMessage()
                            : getNoFingerDetectedMessage();
                    sink.onAdditionalSampleRequested(
                            EnrollmentErrorCode.FINGER_NOT_DETECTED,
                            EnrollmentQualityCode.FINGER_NOT_DETECTED,
                            msg,
                            Collections.<String>emptyList(),
                            null);
                    continue;
                }

                SensorAcquisitionSample sample = outcome.getSample();
                if (sample != null) {
                    if (sample.getTechnology() != session.getTechnology()) {
                        throw new BiometricSubsystemException(EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED,
                                "The sample does not belong to the selected sensor.");
                    }
                    for (String code : getProcessingStageCodes()) {
                        signal.throwIfCanceled();
                        enterStage(stagesByCode, code, executed, sink);
                    }

                    TrustedBiometricSubsystem.QualityAssessment assessment =
                            subsystem.evaluateSampleQuality(session, sample);
                    QualityInterpretation decision = interpretQuality(sample, assessment);
                    if (!decision.accepted) {
                        rejected++;
                        sink.onAdditionalSampleRequested(
                                decision.errorCode,
                                decision.qualityCode,
                                decision.remediationMessage,
                                sample.getMissingRegions(),
                                sample.getRemainingSamplesHint());
                        continue;
                    }
                    accepted++;
                }

                if (outcome.getType() == TrustedBiometricSubsystem.AcquisitionOutcome.Type.COMPLETED_BY_HARDWARE) {
                    enterStage(stagesByCode, getCoverageStageCode(), executed, sink);
                    if (sample != null) {
                        sink.onSampleAccepted(
                                sample,
                                new TrustedBiometricSubsystem.CoverageAssessment(true, sample.getCoveragePercent(), 0, Collections.<String>emptyList()));
                    }
                    coverageComplete = true;
                    break;
                }

                enterStage(stagesByCode, getCoverageStageCode(), executed, sink);
                TrustedBiometricSubsystem.CoverageAssessment coverage =
                        subsystem.evaluateEnrollmentCoverage(session);
                if (coverage == null) {
                    throw new BiometricSubsystemException(
                            EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED,
                            "Trusted biometric subsystem returned no coverage assessment.",
                            true,
                            null);
                }

                if (sample != null) {
                    sink.onSampleAccepted(sample, coverage);
                }

                if (coverage.isComplete()) {
                    coverageComplete = true;
                } else {
                    sink.onAdditionalSampleRequested(
                            EnrollmentErrorCode.INSUFFICIENT_COVERAGE,
                            EnrollmentQualityCode.INSUFFICIENT_COVERAGE,
                            getInsufficientCoverageMessage(coverage.getMissingRegions()),
                            coverage.getMissingRegions(),
                            coverage.getRemainingSamplesHint());
                }
            }

            signal.throwIfCanceled();
            for (String code : getFinalizationStageCodes()) {
                signal.throwIfCanceled();
                enterStage(stagesByCode, code, executed, sink);
            }

            TrustedBiometricSubsystem.EnrollmentConfirmation confirmation =
                    subsystem.commitEnrollmentInTrustedEnvironment(session);
            if (confirmation == null || !confirmation.isStoredInTrustedEnvironment()) {
                throw new BiometricSubsystemException(
                        EnrollmentErrorCode.ENROLLMENT_FAILED,
                        "Trusted biometric subsystem did not confirm secure template storage.",
                        true,
                        null);
            }
            committed = true;

            return EnrollmentResult.success(profile, this, confirmation, accepted, rejected, executed);
        } catch (BiometricSubsystemException ex) {
            if (ex.getErrorCode() == EnrollmentErrorCode.ENROLLMENT_INTERRUPTED || signal.isCanceled()) {
                return EnrollmentResult.interrupted(profile, this, ex.getMessage(), accepted, rejected, executed);
            }
            return EnrollmentResult.failed(profile, this, ex.getErrorCode(), ex.getMessage(), accepted, rejected, executed);
        } catch (RuntimeException ex) {
            if (signal.isCanceled()) {
                return EnrollmentResult.interrupted(profile, this, "Fingerprint enrollment was interrupted.", accepted, rejected, executed);
            }
            return EnrollmentResult.failed(
                    profile,
                    this,
                    EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED,
                    "The biometric subsystem stopped responding.",
                    accepted,
                    rejected,
                    executed);
        } finally {
            if (session != null && !committed && sessionAborted.compareAndSet(false, true)) {
                try {
                    subsystem.abortSession(session);
                } catch (RuntimeException ignored) {
                    // Always release subsystem resources on abnormal exit.
                }
            }
        }
    }

    protected static Map<String, EnrollmentStageSpec> indexStages(List<EnrollmentStageSpec> stages) {
        Map<String, EnrollmentStageSpec> map = new LinkedHashMap<>();
        for (EnrollmentStageSpec stage : stages) {
            map.put(stage.getCode(), stage);
        }
        return map;
    }

    private static void enterStage(
            Map<String, EnrollmentStageSpec> stagesByCode,
            String code,
            List<String> executed,
            EnrollmentProgressListener sink) {
        EnrollmentStageSpec stage = stagesByCode.get(code);
        if (stage == null) {
            throw new IllegalStateException("Unknown enrollment stage code: " + code);
        }
        executed.add(code);
        sink.onStageEntered(stage);
    }

    protected static final class QualityInterpretation {
        final boolean accepted;
        final EnrollmentErrorCode errorCode;
        final EnrollmentQualityCode qualityCode;
        final String remediationMessage;

        private QualityInterpretation(
                boolean accepted,
                EnrollmentErrorCode errorCode,
                EnrollmentQualityCode qualityCode,
                String remediationMessage) {
            this.accepted = accepted;
            this.errorCode = errorCode;
            this.qualityCode = qualityCode;
            this.remediationMessage = remediationMessage;
        }

        public static QualityInterpretation accept() {
            return new QualityInterpretation(true, null, EnrollmentQualityCode.GOOD, null);
        }

        public static QualityInterpretation reject(
                EnrollmentErrorCode errorCode,
                EnrollmentQualityCode qualityCode,
                String remediationMessage) {
            return new QualityInterpretation(false, errorCode, qualityCode, remediationMessage);
        }
    }

    protected static EnrollmentErrorCode mapQualityToError(EnrollmentQualityCode code) {
        if (code == null) return EnrollmentErrorCode.POOR_QUALITY;
        switch (code) {
            case FINGER_NOT_DETECTED:
                return EnrollmentErrorCode.FINGER_NOT_DETECTED;
            case INCOMPLETE_ACQUISITION:
            case MOVEMENT_TOO_FAST:
            case MOVEMENT_TOO_SLOW:
                return EnrollmentErrorCode.INCOMPLETE_ACQUISITION;
            case INSUFFICIENT_COVERAGE:
                return EnrollmentErrorCode.INSUFFICIENT_COVERAGE;
            default:
                return EnrollmentErrorCode.POOR_QUALITY;
        }
    }
}
