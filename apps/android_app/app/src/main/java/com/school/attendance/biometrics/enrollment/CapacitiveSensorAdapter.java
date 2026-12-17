package com.school.attendance.biometrics.enrollment;

import java.util.Arrays;
import java.util.Collections;
import java.util.List;

/**
 * 9-stage enrollment workflow for capacitive fingerprint sensors (rear, side/power, or surface).
 */
public final class CapacitiveSensorAdapter extends AbstractFingerprintEnrollmentWorkflow {

    @Override
    public String verificationGuidance() {
        return "Rest your finger flat against the sensor and hold still.";
    }

    private static final List<EnrollmentStageSpec> STAGES = Collections.unmodifiableList(Arrays.asList(
            new EnrollmentStageSpec(
                    1,
                    "CAP_SENSOR_INIT",
                    "Sensor Initialization",
                    "Initialize capacitive sensing hardware and activate the sensing array.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Initialize the capacitive sensing hardware.",
                            "Activate the capacitive sensing array.",
                            "Prepare the sensor for fingerprint acquisition."),
                    false),
            new EnrollmentStageSpec(
                    2,
                    "CAP_FINGER_DETECTION",
                    "Finger Detection",
                    "Detect physical contact between the finger and the sensor surface.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Detect physical contact between the finger and sensor surface.",
                            "Activate the sensing elements when contact is detected."),
                    true),
            new EnrollmentStageSpec(
                    3,
                    "CAP_MEASUREMENT",
                    "Capacitive Measurement",
                    "Measure electrical capacitance variations separating ridges from valleys.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Measure electrical capacitance variations across the sensor array.",
                            "Distinguish fingerprint ridges from valleys based on electrical characteristics."),
                    true),
            new EnrollmentStageSpec(
                    4,
                    "CAP_DATA_ACQUISITION",
                    "Fingerprint Data Acquisition",
                    "Digitize measured capacitance values for the available fingerprint region.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Convert measured capacitance values into digital fingerprint data.",
                            "Capture the available fingerprint region inside isolated memory."),
                    true),
            new EnrollmentStageSpec(
                    5,
                    "CAP_PROCESSING",
                    "Fingerprint Processing",
                    "Denoise, enhance ridge-valley contrast, and assess sample quality.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Reduce electrical and measurement noise.",
                            "Improve ridge and valley representation.",
                            "Evaluate the quality of the acquired fingerprint data."),
                    false),
            new EnrollmentStageSpec(
                    6,
                    "CAP_FEATURE_EXTRACTION",
                    "Feature Extraction",
                    "Extract ridge endings, bifurcations, orientations, and related features.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Identify fingerprint ridge endings, bifurcations, orientations, and other useful characteristics."),
                    false),
            new EnrollmentStageSpec(
                    7,
                    "CAP_COVERAGE_ASSESSMENT",
                    "Enrollment Coverage Assessment",
                    "Evaluate completeness and identify missing regions; continue sampling if needed.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Evaluate whether sufficient fingerprint information has been collected.",
                            "Identify missing or insufficient fingerprint regions.",
                            "Continue collecting samples as required by the trusted subsystem."),
                    false),
            new EnrollmentStageSpec(
                    8,
                    "CAP_TEMPLATE_GENERATION",
                    "Fingerprint Template Generation",
                    "Generate the biometric representation inside the trusted biometric subsystem.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Generate the biometric representation using the trusted biometric subsystem."),
                    false),
            new EnrollmentStageSpec(
                    9,
                    "CAP_SECURE_ENROLLMENT",
                    "Secure Enrollment",
                    "Protect the template inside the trusted biometric environment and confirm.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Transfer and protect the biometric template within the device's trusted biometric environment.",
                            "Complete registration only after successful enrollment confirmation."),
                    false)
    ));

    @Override
    public FingerprintSensorTechnology getTechnology() {
        return FingerprintSensorTechnology.CAPACITIVE;
    }

    @Override
    public String getAcquisitionMechanismSummary() {
        return "Micro-capacitor electrode array measuring local electrical capacitance differences between skin ridges in direct contact and air-filled valleys.";
    }

    @Override
    public List<EnrollmentStageSpec> getStages() {
        return STAGES;
    }

    @Override
    protected String getInitializationStageCode() {
        return "CAP_SENSOR_INIT";
    }

    @Override
    protected List<String> getAcquisitionStageCodes() {
        return Arrays.asList("CAP_FINGER_DETECTION", "CAP_MEASUREMENT", "CAP_DATA_ACQUISITION");
    }

    @Override
    protected List<String> getProcessingStageCodes() {
        return Arrays.asList("CAP_PROCESSING", "CAP_FEATURE_EXTRACTION");
    }

    @Override
    protected String getCoverageStageCode() {
        return "CAP_COVERAGE_ASSESSMENT";
    }

    @Override
    protected List<String> getFinalizationStageCodes() {
        return Arrays.asList("CAP_TEMPLATE_GENERATION", "CAP_SECURE_ENROLLMENT");
    }

    @Override
    protected QualityInterpretation interpretQuality(
            SensorAcquisitionSample sample,
            TrustedBiometricSubsystem.QualityAssessment assessment) {
        EnrollmentQualityCode code = assessment != null ? assessment.getQualityCode() : sample.getQualityCode();
        boolean accepted = (assessment == null || assessment.isAccepted()) && code.isAcceptable();
        if (accepted) {
            return QualityInterpretation.accept();
        }
        String customReason = assessment != null ? assessment.getReason() : null;
        if (code == EnrollmentQualityCode.MOISTURE_OR_INTERFERENCE) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.POOR_QUALITY,
                    code,
                    customReason != null ? customReason
                            : "Moisture or electrical interference degraded the capacitive reading. Dry the finger and sensor surface, then present again.");
        }
        if (code == EnrollmentQualityCode.INCOMPLETE_ACQUISITION || code == EnrollmentQualityCode.MOVEMENT_TOO_FAST) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.INCOMPLETE_ACQUISITION,
                    code,
                    customReason != null ? customReason
                            : "Partial capacitive contact captured. Cover the sensor pad cleanly and hold steady until acquisition finishes.");
        }
        if (code == EnrollmentQualityCode.SENSOR_DIRTY) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.POOR_QUALITY,
                    code,
                    customReason != null ? customReason
                            : "Residue on the capacitive array affected signal contrast. Wipe the sensor and present again.");
        }
        return QualityInterpretation.reject(
                mapQualityToError(code),
                code,
                customReason != null ? customReason
                        : "Capacitive sample quality was insufficient. Present the finger again with steady contact.");
    }
}
