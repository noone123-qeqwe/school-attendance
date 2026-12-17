package com.school.attendance.biometrics.enrollment;

import java.util.Arrays;
import java.util.Collections;
import java.util.List;

/**
 * 9-stage enrollment workflow for optical in-display (UDFPS) fingerprint sensors.
 */
public final class OpticalInDisplayAdapter extends AbstractFingerprintEnrollmentWorkflow {

    @Override
    public String verificationGuidance() {
        return "Cover the illuminated area of the screen with your fingertip.";
    }

    private static final List<EnrollmentStageSpec> STAGES = Collections.unmodifiableList(Arrays.asList(
            new EnrollmentStageSpec(
                    1,
                    "OPT_UD_INIT",
                    "Optical Sensor Initialization",
                    "Initialize under-display optical imaging hardware and display sensing region.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Initialize the optical fingerprint imaging hardware.",
                            "Prepare the display and optical sensing components for acquisition."),
                    false),
            new EnrollmentStageSpec(
                    2,
                    "OPT_UD_FINGER_DETECTION",
                    "Finger Detection",
                    "Detect finger presence on the designated in-display sensing region.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Collections.singletonList(
                            "Detect the presence of a finger on the designated sensing region."),
                    true),
            new EnrollmentStageSpec(
                    3,
                    "OPT_UD_ILLUMINATION",
                    "Optical Illumination",
                    "Activate supported display illumination to expose the ridge-valley pattern.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Activate the supported illumination mechanism.",
                            "Illuminate the fingerprint contact area to make the fingerprint pattern observable."),
                    true),
            new EnrollmentStageSpec(
                    4,
                    "OPT_UD_IMAGE_ACQUISITION",
                    "Optical Image Acquisition",
                    "Capture under-display fingerprint images of visible ridge and valley patterns.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Capture fingerprint images using the optical sensor.",
                            "Identify the visible ridge and valley patterns inside isolated memory."),
                    true),
            new EnrollmentStageSpec(
                    5,
                    "OPT_UD_IMAGE_PROCESSING",
                    "Image Processing",
                    "Enhance clarity and reduce noise, distortion, and uneven illumination.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Process the captured fingerprint images.",
                            "Improve image clarity.",
                            "Reduce noise, distortion, and inconsistent illumination."),
                    false),
            new EnrollmentStageSpec(
                    6,
                    "OPT_UD_FEATURE_EXTRACTION",
                    "Feature Extraction",
                    "Extract usable fingerprint characteristics from the processed optical images.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Extract useful fingerprint characteristics from the processed images."),
                    false),
            new EnrollmentStageSpec(
                    7,
                    "OPT_UD_COVERAGE_ASSESSMENT",
                    "Enrollment Coverage Assessment",
                    "Evaluate captured regions and collect additional samples if coverage is incomplete.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Evaluate the captured fingerprint regions.",
                            "Identify insufficient coverage and collect additional samples when necessary."),
                    false),
            new EnrollmentStageSpec(
                    8,
                    "OPT_UD_TEMPLATE_GENERATION",
                    "Template Generation",
                    "Generate the biometric template using the trusted enrollment subsystem.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Generate the biometric template using the trusted enrollment subsystem."),
                    false),
            new EnrollmentStageSpec(
                    9,
                    "OPT_UD_SECURE_ENROLLMENT",
                    "Secure Enrollment",
                    "Securely register the fingerprint within the device's biometric environment.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Securely register the fingerprint within the device's biometric environment."),
                    false)
    ));

    @Override
    public FingerprintSensorTechnology getTechnology() {
        return FingerprintSensorTechnology.OPTICAL_IN_DISPLAY;
    }

    @Override
    public String getAcquisitionMechanismSummary() {
        return "Under-display CMOS/optical image sensor paired with localized display illumination (e.g., OLED high-brightness spot) capturing reflected ridge-valley light patterns through the display stack.";
    }

    @Override
    public List<EnrollmentStageSpec> getStages() {
        return STAGES;
    }

    @Override
    protected String getInitializationStageCode() {
        return "OPT_UD_INIT";
    }

    @Override
    protected List<String> getAcquisitionStageCodes() {
        return Arrays.asList("OPT_UD_FINGER_DETECTION", "OPT_UD_ILLUMINATION", "OPT_UD_IMAGE_ACQUISITION");
    }

    @Override
    protected List<String> getProcessingStageCodes() {
        return Arrays.asList("OPT_UD_IMAGE_PROCESSING", "OPT_UD_FEATURE_EXTRACTION");
    }

    @Override
    protected String getCoverageStageCode() {
        return "OPT_UD_COVERAGE_ASSESSMENT";
    }

    @Override
    protected List<String> getFinalizationStageCodes() {
        return Arrays.asList("OPT_UD_TEMPLATE_GENERATION", "OPT_UD_SECURE_ENROLLMENT");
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
        if (code == EnrollmentQualityCode.ILLUMINATION_INCONSISTENT) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.POOR_QUALITY,
                    code,
                    customReason != null ? customReason
                            : "Inconsistent optical illumination or ambient glare reduced ridge contrast. Keep the finger flat over the sensing region and avoid harsh direct glare.");
        }
        if (code == EnrollmentQualityCode.SENSOR_DIRTY) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.POOR_QUALITY,
                    code,
                    customReason != null ? customReason
                            : "Smudges or obstructions over the display sensing region blurred the optical capture. Clean the glass surface and retry.");
        }
        if (code == EnrollmentQualityCode.INCOMPLETE_ACQUISITION || code == EnrollmentQualityCode.MOVEMENT_TOO_FAST) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.INCOMPLETE_ACQUISITION,
                    code,
                    customReason != null ? customReason
                            : "Finger moved or lifted before optical image capture completed. Hold steady over the illuminated region.");
        }
        return QualityInterpretation.reject(
                mapQualityToError(code),
                code,
                customReason != null ? customReason
                        : "Optical in-display sample quality was insufficient. Reposition the finger firmly on the sensing region.");
    }
}
