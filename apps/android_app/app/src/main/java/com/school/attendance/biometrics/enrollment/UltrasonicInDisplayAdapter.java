package com.school.attendance.biometrics.enrollment;

import java.util.Arrays;
import java.util.Collections;
import java.util.List;

/**
 * 10-stage enrollment workflow for ultrasonic in-display (UDFPS) fingerprint sensors.
 */
public final class UltrasonicInDisplayAdapter extends AbstractFingerprintEnrollmentWorkflow {

    @Override
    public String verificationGuidance() {
        return "Hold your finger still over the marked area of the screen.";
    }

    private static final List<EnrollmentStageSpec> STAGES = Collections.unmodifiableList(Arrays.asList(
            new EnrollmentStageSpec(
                    1,
                    "ULT_UD_INIT",
                    "Ultrasonic Sensor Initialization",
                    "Initialize ultrasonic sensing hardware and prepare the transducer array.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Arrays.asList(
                            "Initialize the ultrasonic fingerprint sensing hardware.",
                            "Prepare the ultrasonic transducer array for acquisition."),
                    false),
            new EnrollmentStageSpec(
                    2,
                    "ULT_UD_FINGER_DETECTION",
                    "Finger Detection",
                    "Detect finger contact within the designated ultrasonic sensing region.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Collections.singletonList(
                            "Detect finger contact within the sensing region."),
                    true),
            new EnrollmentStageSpec(
                    3,
                    "ULT_UD_SIGNAL_TRANSMISSION",
                    "Ultrasonic Signal Transmission",
                    "Generate ultrasonic pulses via the sensor's supported transmission mechanism.",
                    ExecutionBoundary.HAL_OR_VENDOR_DRIVER,
                    Collections.singletonList(
                            "Generate ultrasonic signals using the sensor's supported transmission mechanism."),
                    true),
            new EnrollmentStageSpec(
                    4,
                    "ULT_UD_REFLECTION_ACQUISITION",
                    "Acoustic Reflection Acquisition",
                    "Receive reflected ultrasonic waves distinguishing ridges from air valleys.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Receive reflected ultrasonic signals from the fingerprint surface.",
                            "Detect differences in acoustic reflections associated with fingerprint ridge and valley structures."),
                    true),
            new EnrollmentStageSpec(
                    5,
                    "ULT_UD_DATA_RECONSTRUCTION",
                    "Fingerprint Data Reconstruction",
                    "Reconstruct fingerprint characteristics from the acquired acoustic reflections.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Process the received ultrasonic signals.",
                            "Reconstruct the available fingerprint characteristics from the acquired acoustic information."),
                    false),
            new EnrollmentStageSpec(
                    6,
                    "ULT_UD_SIGNAL_PROCESSING",
                    "Signal Processing",
                    "Reduce acoustic noise and improve reliability of the reconstructed data.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Reduce signal noise.",
                            "Improve the reliability of the reconstructed fingerprint representation."),
                    false),
            new EnrollmentStageSpec(
                    7,
                    "ULT_UD_FEATURE_EXTRACTION",
                    "Feature Extraction",
                    "Extract useful fingerprint characteristics from the reconstructed acoustic data.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Extract useful fingerprint characteristics from the reconstructed data."),
                    false),
            new EnrollmentStageSpec(
                    8,
                    "ULT_UD_COVERAGE_ASSESSMENT",
                    "Enrollment Coverage Assessment",
                    "Evaluate quality and completeness and collect additional samples if required.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Arrays.asList(
                            "Evaluate the quality and completeness of the collected fingerprint information.",
                            "Collect additional samples when required."),
                    false),
            new EnrollmentStageSpec(
                    9,
                    "ULT_UD_TEMPLATE_GENERATION",
                    "Template Generation",
                    "Generate the biometric template through the trusted biometric subsystem.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Generate the biometric template through the trusted biometric subsystem."),
                    false),
            new EnrollmentStageSpec(
                    10,
                    "ULT_UD_SECURE_ENROLLMENT",
                    "Secure Enrollment",
                    "Store and protect enrolled biometric information in the secure architecture.",
                    ExecutionBoundary.TEE_OR_STRONGBOX,
                    Collections.singletonList(
                            "Store and protect the enrolled biometric information using the device's secure biometric architecture."),
                    false)
    ));

    @Override
    public FingerprintSensorTechnology getTechnology() {
        return FingerprintSensorTechnology.ULTRASONIC_IN_DISPLAY;
    }

    @Override
    public String getAcquisitionMechanismSummary() {
        return "Under-display piezoelectric/PMUT ultrasonic transducer array emitting high-frequency acoustic pulses and measuring echo amplitude/time-of-flight differences caused by acoustic impedance mismatch between skin ridges and air valleys.";
    }

    @Override
    public List<EnrollmentStageSpec> getStages() {
        return STAGES;
    }

    @Override
    protected String getInitializationStageCode() {
        return "ULT_UD_INIT";
    }

    @Override
    protected List<String> getAcquisitionStageCodes() {
        return Arrays.asList(
                "ULT_UD_FINGER_DETECTION",
                "ULT_UD_SIGNAL_TRANSMISSION",
                "ULT_UD_REFLECTION_ACQUISITION");
    }

    @Override
    protected List<String> getProcessingStageCodes() {
        return Arrays.asList(
                "ULT_UD_DATA_RECONSTRUCTION",
                "ULT_UD_SIGNAL_PROCESSING",
                "ULT_UD_FEATURE_EXTRACTION");
    }

    @Override
    protected String getCoverageStageCode() {
        return "ULT_UD_COVERAGE_ASSESSMENT";
    }

    @Override
    protected List<String> getFinalizationStageCodes() {
        return Arrays.asList("ULT_UD_TEMPLATE_GENERATION", "ULT_UD_SECURE_ENROLLMENT");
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
        if (code == EnrollmentQualityCode.ACOUSTIC_COUPLING_WEAK) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.POOR_QUALITY,
                    code,
                    customReason != null ? customReason
                            : "Weak acoustic coupling prevented reliable ultrasonic reflection (for example, an air gap, very dry skin, or an incompatible screen protector). Apply even, firm contact.");
        }
        if (code == EnrollmentQualityCode.INCOMPLETE_ACQUISITION || code == EnrollmentQualityCode.MOVEMENT_TOO_FAST) {
            return QualityInterpretation.reject(
                    EnrollmentErrorCode.INCOMPLETE_ACQUISITION,
                    code,
                    customReason != null ? customReason
                            : "Ultrasonic pulse-echo sweep was interrupted by movement or early lift. Keep the finger stationary during acquisition.");
        }
        return QualityInterpretation.reject(
                mapQualityToError(code),
                code,
                customReason != null ? customReason
                        : "Ultrasonic sample quality was insufficient. Maintain firm, even contact on the sensing region and retry.");
    }
}
