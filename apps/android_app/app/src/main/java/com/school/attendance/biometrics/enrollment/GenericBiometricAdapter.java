package com.school.attendance.biometrics.enrollment;

import java.util.Arrays;
import java.util.Collections;
import java.util.List;

/**
 * Adaptive enrollment workflow for additional fingerprint sensor technologies (for example,
 * thermal sweep, RF/active-electric, multispectral optical, or TFT large-area sensors).
 *
 * <p>Intentionally makes no assumption that the hardware uses electrical capacitance, optical
 * imaging, or ultrasonic reflection; it relies on the sensor's declared native acquisition method
 * and trusted biometric subsystem.
 */
public final class GenericBiometricAdapter extends AbstractFingerprintEnrollmentWorkflow {

    @Override
    public String verificationGuidance() {
        return "Confirm with the biometric method shown by your device.";
    }

    private static final List<EnrollmentStageSpec> STAGES = Collections.unmodifiableList(Arrays.asList(
            new EnrollmentStageSpec(
                    1,
                    "GEN_SENSOR_INIT",
                    "Native Sensor Initialization",
                    "Detect sensor capabilities, identify its native acquisition method, and initialize hardware.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Verify the sensor type and declared native acquisition capabilities.",
                            "Initialize the sensor hardware through its native driver or certified SDK."),
                    false),
            new EnrollmentStageSpec(
                    2,
                    "GEN_FINGER_DETECTION",
                    "Finger Presence Detection",
                    "Detect finger presence using the sensor's native sensing trigger.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Collections.singletonList(
                            "Await finger presence or sweep initiation via the sensor's native detection mechanism."),
                    true),
            new EnrollmentStageSpec(
                    3,
                    "GEN_NATIVE_ACQUISITION",
                    "Native Fingerprint Acquisition",
                    "Acquire fingerprint data using the sensor's native physical transducer.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Perform compatible fingerprint acquisition using the sensor's declared native method."),
                    true),
            new EnrollmentStageSpec(
                    4,
                    "GEN_PROCESSING_AND_QUALITY",
                    "Native Processing & Quality Assessment",
                    "Execute modality-appropriate signal processing and quality evaluation.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Apply compatible preprocessing defined by the sensor subsystem.",
                            "Perform fingerprint quality assessment."),
                    false),
            new EnrollmentStageSpec(
                    5,
                    "GEN_FEATURE_EXTRACTION",
                    "Feature Extraction",
                    "Extract supported biometric features from the processed native data.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Extract supported biometric features without assuming capacitive, optical, or ultrasonic formatting."),
                    false),
            new EnrollmentStageSpec(
                    6,
                    "GEN_COVERAGE_ASSESSMENT",
                    "Enrollment Coverage Assessment",
                    "Evaluate completeness using the trusted subsystem and repeat acquisition if needed.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Evaluate enrollment completeness and request additional samples as required by the trusted subsystem."),
                    false),
            new EnrollmentStageSpec(
                    7,
                    "GEN_TEMPLATE_GENERATION",
                    "Template Generation",
                    "Generate the biometric template through the trusted biometric subsystem.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Generate the biometric template through the trusted biometric subsystem."),
                    false),
            new EnrollmentStageSpec(
                    8,
                    "GEN_SECURE_ENROLLMENT",
                    "Secure Enrollment",
                    "Store and protect the biometric template inside the trusted environment.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Complete secure enrollment inside the trusted biometric environment and confirm."),
                    false)
    ));

    @Override
    public FingerprintSensorTechnology getTechnology() {
        return FingerprintSensorTechnology.OTHER;
    }

    @Override
    public String getAcquisitionMechanismSummary() {
        return "Sensor-defined native acquisition mechanism reported by the hardware capability profile (without assuming capacitance, optical imaging, or ultrasonic reflection).";
    }

    @Override
    public List<EnrollmentStageSpec> getStages() {
        return STAGES;
    }

    @Override
    public boolean supportsProfile(SensorCapabilityProfile profile) {
        if (profile == null) return false;
        if (!profile.isDisclosedByPlatform()
                || profile.getTechnology() == FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED) {
            return true; // Verification is delegated. No application acquisition session is permitted.
        }
        return profile.getTechnology() == FingerprintSensorTechnology.OTHER
                && profile.getNativeAcquisitionMethod() != null
                && !profile.getNativeAcquisitionMethod().trim().isEmpty();
    }

    @Override
    protected String getInitializationStageCode() {
        return "GEN_SENSOR_INIT";
    }

    @Override
    protected List<String> getAcquisitionStageCodes() {
        return Arrays.asList("GEN_FINGER_DETECTION", "GEN_NATIVE_ACQUISITION");
    }

    @Override
    protected List<String> getProcessingStageCodes() {
        return Arrays.asList("GEN_PROCESSING_AND_QUALITY", "GEN_FEATURE_EXTRACTION");
    }

    @Override
    protected String getCoverageStageCode() {
        return "GEN_COVERAGE_ASSESSMENT";
    }

    @Override
    protected List<String> getFinalizationStageCodes() {
        return Arrays.asList("GEN_TEMPLATE_GENERATION", "GEN_SECURE_ENROLLMENT");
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
        if (code == EnrollmentQualityCode.MOVEMENT_TOO_SLOW || code == EnrollmentQualityCode.MOVEMENT_TOO_FAST) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.INCOMPLETE_ACQUISITION,
                    code,
                    customReason != null ? customReason
                            : "Sensor acquisition speed was outside the native operating range. Repeat the presentation smoothly.");
        }
        return QualityInterpretation.reject(
                mapQualityToError(code),
                code,
                customReason != null ? customReason
                        : "Captured sample did not satisfy the sensor's native quality threshold. Present the finger again.");
    }
}
