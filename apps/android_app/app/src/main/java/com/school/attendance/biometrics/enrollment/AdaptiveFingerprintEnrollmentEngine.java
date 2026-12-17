package com.school.attendance.biometrics.enrollment;

import java.util.ArrayList;
import java.util.Collections;
import java.util.EnumMap;
import java.util.List;
import java.util.Map;
import java.util.Objects;

/**
 * Centralized adaptive fingerprint enrollment engine.
 *
 * <p>Probes available {@link TrustedBiometricSubsystem} instances, selects the matching
 * sensor-technology-specific {@link FingerprintEnrollmentWorkflow}, and executes enrollment solely
 * against genuine hardware capabilities. When the operating system controls enrollment internally
 * and does not expose multi-sample enrollment APIs to applications, the engine reports
 * {@link EnrollmentResult.Status#DELEGATED_TO_OS_SUBSYSTEM} rather than simulating acquisition.
 */
public final class AdaptiveFingerprintEnrollmentEngine {

    private final List<TrustedBiometricSubsystem> subsystems;
    private final GenericBiometricAdapter platformAdapter = new GenericBiometricAdapter();
    private final Map<FingerprintSensorTechnology, FingerprintEnrollmentWorkflow> workflows =
            new EnumMap<>(FingerprintSensorTechnology.class);

    public AdaptiveFingerprintEnrollmentEngine(TrustedBiometricSubsystem primarySubsystem) {
        this(Collections.singletonList(Objects.requireNonNull(primarySubsystem, "primarySubsystem")));
    }

    public AdaptiveFingerprintEnrollmentEngine(List<TrustedBiometricSubsystem> subsystems) {
        if (subsystems == null || subsystems.isEmpty()) {
            throw new IllegalArgumentException("At least one TrustedBiometricSubsystem must be provided.");
        }
        this.subsystems = Collections.unmodifiableList(new ArrayList<>(subsystems));
        registerDefaultWorkflows();
    }

    private void registerDefaultWorkflows() {
        registerWorkflow(new CapacitiveSensorAdapter());
        registerWorkflow(new OpticalInDisplayAdapter());
        registerWorkflow(new UltrasonicInDisplayAdapter());
        registerWorkflow(new OpticalSurfaceAdapter());
        registerWorkflow(platformAdapter);
    }

    /**
     * Registers or replaces a workflow for a specific sensor technology.
     */
    public synchronized void registerWorkflow(FingerprintEnrollmentWorkflow workflow) {
        Objects.requireNonNull(workflow, "workflow");
        workflows.put(workflow.getTechnology(), workflow);
    }

    public synchronized FingerprintEnrollmentWorkflow getWorkflow(FingerprintSensorTechnology technology) {
        return technology != null ? workflows.get(technology) : null;
    }

    public synchronized Map<FingerprintSensorTechnology, FingerprintEnrollmentWorkflow> getRegisteredWorkflows() {
        return Collections.unmodifiableMap(new EnumMap<>(workflows));
    }

    /**
     * Selects the active subsystem and probes its capability profile.
     *
     * <p>Prefers a subsystem reporting present hardware with exposed multi-sample enrollment (such
     * as a connected certified vendor hardware adapter or privileged HAL); otherwise prefers a
     * subsystem reporting present hardware; otherwise returns the first probed profile.
     */
    public ProbeSelection inspectDeviceCapabilities() {
        return probe(false);
    }

    private ProbeSelection probe(boolean forVerification) {
        ProbeSelection first = null;
        ProbeSelection firstWithHardware = null;

        for (TrustedBiometricSubsystem subsystem : subsystems) {
            if (subsystem == null) continue;
            SensorCapabilityProfile profile;
            try {
                profile = subsystem.probeCapabilities();
            } catch (RuntimeException ex) {
                profile = SensorCapabilityProfile.builder(FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED)
                        .hardwarePresent(false)
                        .availabilityError(EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED)
                        .disclosureNote("The biometric service did not respond.")
                        .build();
            }
            if (profile == null) continue;
            ProbeSelection candidate = new ProbeSelection(subsystem, profile);
            if (first == null) first = candidate;
            if (!profile.isHardwarePresent()) continue;
            EnrollmentErrorCode error = profile.getAvailabilityError();
            if (forVerification) {
                if (error == null && profile.hasEnrolledBiometrics() && verificationAdapter(profile) != null) {
                    return candidate;
                }
            } else if (error == null || error == EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED) {
                if (profile.exposesMultiSampleEnrollment() && selectWorkflow(profile) != null) {
                    return candidate;
                }
            } else {
                continue;
            }
            if (firstWithHardware == null) firstWithHardware = candidate;
        }

        if (firstWithHardware != null) return firstWithHardware;
        if (first != null) return first;

        SensorCapabilityProfile missing = SensorCapabilityProfile.builder(FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED)
                .hardwarePresent(false)
                .biometricStrength(SensorCapabilityProfile.BiometricStrength.NONE)
                .availabilityError(EnrollmentErrorCode.NO_HARDWARE)
                .build();
        return new ProbeSelection(subsystems.get(0), missing);
    }

    /**
     * Resolves the sensor-specific workflow matching the given capability profile, or {@code null}
     * if the technology is undisclosed or unsupported.
     */
    public synchronized FingerprintEnrollmentWorkflow selectWorkflow(SensorCapabilityProfile profile) {
        if (profile == null || !profile.isDisclosedByPlatform()
                || profile.getTechnology() == FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED) {
            return null;
        }
        FingerprintEnrollmentWorkflow candidate = workflows.get(profile.getTechnology());
        if (candidate != null && candidate.supportsProfile(profile)) {
            return candidate;
        }
        return null;
    }

    private FingerprintSensorAdapter verificationAdapter(SensorCapabilityProfile profile) {
        if (!profile.isDisclosedByPlatform()
                || profile.getTechnology() == FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED) {
            return platformAdapter;
        }
        FingerprintEnrollmentWorkflow selected = selectWorkflow(profile);
        return selected instanceof FingerprintSensorAdapter ? (FingerprintSensorAdapter) selected : null;
    }

    /** A fresh probe precedes every key operation, including registration proof of possession. */
    public void beginVerification(FingerprintSensorAdapter.TrustedVerification operation)
            throws BiometricSubsystemException {
        ProbeSelection selection = probe(true);
        SensorCapabilityProfile profile = selection.getProfile();
        EnrollmentErrorCode error = profile.getAvailabilityError();
        if (error == null && !profile.isHardwarePresent()) error = EnrollmentErrorCode.NO_HARDWARE;
        if (error == null && !profile.hasEnrolledBiometrics()) error = EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED;
        if (error != null) {
            throw new BiometricSubsystemException(error, "Device verification is unavailable.");
        }

        FingerprintSensorAdapter selected = verificationAdapter(profile);
        if (selected == null) {
            throw new BiometricSubsystemException(EnrollmentErrorCode.UNSUPPORTED_SENSOR_TECHNOLOGY,
                    "The selected sensor has no trusted verification adapter.");
        }
        selected.beginVerification(selection.getSubsystem(), profile, operation);
    }

    /**
     * Executes the adaptive enrollment process from capability inspection through final hardware
     * confirmation or honest delegation/error reporting.
     */
    public EnrollmentResult enroll(
            EnrollmentCancellationSignal cancellation,
            EnrollmentProgressListener listener) {
        EnrollmentProgressListener sink = listener != null ? listener : new EnrollmentProgressListener() {};
        ProbeSelection selection = inspectDeviceCapabilities();
        SensorCapabilityProfile profile = selection.getProfile();
        FingerprintEnrollmentWorkflow workflow = selectWorkflow(profile);

        if (workflow != null) {
            sink.onWorkflowSelected(profile, workflow);
        }

        if (!profile.isHardwarePresent()) {
            EnrollmentErrorCode code = profile.getAvailabilityError() != null
                    ? profile.getAvailabilityError()
                    : EnrollmentErrorCode.NO_HARDWARE;
            EnrollmentResult result = EnrollmentResult.failed(
                    profile,
                    workflow,
                    code,
                    profile.getDisclosureNote() != null
                            ? profile.getDisclosureNote()
                            : "No fingerprint sensor hardware was detected on this device.",
                    0,
                    0,
                    Collections.<String>emptyList());
            sink.onCompleted(result);
            return result;
        }

        if (profile.getAvailabilityError() != null
                && profile.getAvailabilityError() != EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED) {
            EnrollmentResult result = EnrollmentResult.failed(
                    profile,
                    workflow,
                    profile.getAvailabilityError(),
                    profile.getDisclosureNote() != null
                            ? profile.getDisclosureNote()
                            : "Fingerprint sensor is currently unavailable (" + profile.getAvailabilityError().name() + ").",
                    0,
                    0,
                    Collections.<String>emptyList());
            sink.onCompleted(result);
            return result;
        }

        if (!profile.exposesMultiSampleEnrollment() || !profile.isDisclosedByPlatform()
                || profile.getTechnology() == FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED) {
            String reason = profile.getDisclosureNote() != null
                    ? profile.getDisclosureNote()
                    : "The operating system manages fingerprint acquisition, template generation, and secure enrollment internally and does not expose multi-sample enrollment APIs to applications.";
            sink.onDelegatedToTrustedSubsystem(profile, reason);
            EnrollmentResult result = EnrollmentResult.delegatedToOsSubsystem(
                    profile,
                    workflow,
                    EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX,
                    reason);
            sink.onCompleted(result);
            return result;
        }

        if (workflow == null) {
            EnrollmentResult result = EnrollmentResult.unsupported(
                    profile,
                    EnrollmentErrorCode.UNSUPPORTED_SENSOR_TECHNOLOGY,
                    "No compatible enrollment workflow is registered for sensor technology: "
                            + profile.getTechnology().getDisplayName() + ".");
            sink.onCompleted(result);
            return result;
        }

        EnrollmentResult result = workflow.execute(profile, selection.getSubsystem(), cancellation, sink);
        sink.onCompleted(result);
        return result;
    }

    public static final class ProbeSelection {
        private final TrustedBiometricSubsystem subsystem;
        private final SensorCapabilityProfile profile;

        public ProbeSelection(TrustedBiometricSubsystem subsystem, SensorCapabilityProfile profile) {
            this.subsystem = Objects.requireNonNull(subsystem, "subsystem");
            this.profile = Objects.requireNonNull(profile, "profile");
        }

        public TrustedBiometricSubsystem getSubsystem() {
            return subsystem;
        }

        public SensorCapabilityProfile getProfile() {
            return profile;
        }
    }
}
