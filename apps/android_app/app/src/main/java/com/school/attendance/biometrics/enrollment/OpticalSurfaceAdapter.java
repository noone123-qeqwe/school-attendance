package com.school.attendance.biometrics.enrollment;

import java.util.Arrays;
import java.util.Collections;
import java.util.List;

/**
 * 9-stage enrollment workflow for dedicated optical surface fingerprint sensors (e.g., FTIR prism
 * or external USB/platen optical scanners).
 */
public final class OpticalSurfaceAdapter extends AbstractFingerprintEnrollmentWorkflow {

    @Override
    public String verificationGuidance() {
        return "Place your fingertip flat on the scanner glass.";
    }

    private static final List<EnrollmentStageSpec> STAGES = Collections.unmodifiableList(Arrays.asList(
            new EnrollmentStageSpec(
                    1,
                    "OPT_SURF_INIT",
                    "Optical Surface Sensor Initialization",
                    "Initialize the dedicated optical scanner platen, internal LED emitter, and imager.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Initialize the dedicated optical surface scanner hardware.",
                            "Calibrate baseline platen dark/reference level without display involvement."),
                    false),
            new EnrollmentStageSpec(
                    2,
                    "OPT_SURF_FINGER_DETECTION",
                    "Finger Contact Detection",
                    "Detect direct finger placement on the optical platen surface.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Collections.singletonList(
                            "Detect finger presence and contact stability on the exposed optical platen."),
                    true),
            new EnrollmentStageSpec(
                    3,
                    "OPT_SURF_PRISM_ILLUMINATION",
                    "Dedicated Platen Illumination",
                    "Activate the sensor's integrated LED/prism illumination (such as FTIR).",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Enable the integrated internal light source at the configured optical angle.",
                            "Produce ridge-valley optical contrast via total internal reflection attenuation (without illuminating a device screen)."),
                    true),
            new EnrollmentStageSpec(
                    4,
                    "OPT_SURF_IMAGE_ACQUISITION",
                    "Surface Image Acquisition",
                    "Capture the high-contrast optical image of the finger pressed on the platen.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Capture fingerprint image frames from the dedicated CMOS/CCD imager into protected processing memory."),
                    true),
            new EnrollmentStageSpec(
                    5,
                    "OPT_SURF_IMAGE_PROCESSING",
                    "Image Processing",
                    "Correct optical geometry, remove platen noise, and evaluate image quality.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Correct trapezoidal/lens distortion from prism optics.",
                            "Suppress residual ghosting, background noise, and uneven contact contrast.",
                            "Evaluate image quality using sensor-appropriate quality metrics."),
                    false),
            new EnrollmentStageSpec(
                    6,
                    "OPT_SURF_FEATURE_EXTRACTION",
                    "Feature Extraction",
                    "Extract ridge endings, bifurcations, and orientation fields from the corrected image.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Extract fingerprint minutiae and orientation features from the processed platen image."),
                    false),
            new EnrollmentStageSpec(
                    7,
                    "OPT_SURF_COVERAGE_ASSESSMENT",
                    "Enrollment Coverage Assessment",
                    "Assess captured surface area and consistency across samples.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Verify sufficient ridge area and quality consistency across collected frames.",
                            "Request additional samples whenever the trusted subsystem indicates incomplete enrollment."),
                    false),
            new EnrollmentStageSpec(
                    8,
                    "OPT_SURF_TEMPLATE_GENERATION",
                    "Template Generation",
                    "Synthesize the biometric template inside the trusted enrollment subsystem.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Generate the biometric template through the trusted biometric subsystem or certified scanner module."),
                    false),
            new EnrollmentStageSpec(
                    9,
                    "OPT_SURF_SECURE_ENROLLMENT",
                    "Secure Enrollment",
                    "Store and protect the template inside the trusted environment and confirm.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Commit and protect the biometric template inside the trusted biometric environment without exposing raw images to app storage."),
                    false)
    ));

    @Override
    public FingerprintSensorTechnology getTechnology() {
        return FingerprintSensorTechnology.OPTICAL_SURFACE;
    }

    @Override
    public String getAcquisitionMechanismSummary() {
        return "Dedicated exposed optical platen (typically frustrated total internal reflection prism with an integrated LED emitter and CMOS/CCD imager, independent of any display panel).";
    }

    @Override
    public List<EnrollmentStageSpec> getStages() {
        return STAGES;
    }

    @Override
    protected String getInitializationStageCode() {
        return "OPT_SURF_INIT";
    }

    @Override
    protected List<String> getAcquisitionStageCodes() {
        return Arrays.asList("OPT_SURF_FINGER_DETECTION", "OPT_SURF_PRISM_ILLUMINATION", "OPT_SURF_IMAGE_ACQUISITION");
    }

    @Override
    protected List<String> getProcessingStageCodes() {
        return Arrays.asList("OPT_SURF_IMAGE_PROCESSING", "OPT_SURF_FEATURE_EXTRACTION");
    }

    @Override
    protected String getCoverageStageCode() {
        return "OPT_SURF_COVERAGE_ASSESSMENT";
    }

    @Override
    protected List<String> getFinalizationStageCodes() {
        return Arrays.asList("OPT_SURF_TEMPLATE_GENERATION", "OPT_SURF_SECURE_ENROLLMENT");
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
        if (code == EnrollmentQualityCode.SENSOR_DIRTY) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.POOR_QUALITY,
                    code,
                    customReason != null ? customReason
                            : "Residue or latent prints on the optical platen degraded image contrast. Clean the platen and retry.");
        }
        if (code == EnrollmentQualityCode.ILLUMINATION_INCONSISTENT) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.POOR_QUALITY,
                    code,
                    customReason != null ? customReason
                            : "Platen illumination contrast was inconsistent (dry skin or light leakage). Press flat and evenly on the platen.");
        }
        return QualityInterpretation.reject(
                mapQualityToError(code),
                code,
                customReason != null ? customReason
                        : "Optical surface capture did not meet quality requirements. Present the finger flat and steady on the platen.");
    }
}
