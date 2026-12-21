package com.school.attendance.biometrics.enrollment;

/**
 * Evaluates independent platform observations for strict fingerprint-only eligibility.
 *
 * <p>Security invariant: Android's {@code BIOMETRIC_STRONG} allows any strong biometric
 * modality (fingerprint, face, or iris). Therefore, on multi-biometric Android devices
 * (devices reporting face or iris hardware alongside fingerprint), generic BiometricPrompt
 * CANNOT guarantee fingerprint-only authentication unless a verified vendor fingerprint-only
 * provider is available. Those devices are classified as {@code general-only} so strict
 * Fingerprint Verification remains disabled rather than falsely accepting face unlock.
 */
public final class FingerprintCapabilities {
    public static final String EVIDENCE_DEDICATED_FINGERPRINT = "android_dedicated_fingerprint_hardware";
    public static final String EVIDENCE_VENDOR_FINGERPRINT = "android_vendor_fingerprint_only";
    public static final String EVIDENCE_MULTI_BIOMETRIC = "android_multi_biometric_cannot_guarantee_fingerprint";
    public static final String EVIDENCE_GENERAL_BIOMETRIC = "android_biometric_strong";
    public static final String EVIDENCE_NONE = "none";

    public enum State { YES, NO, UNKNOWN, ERROR }
    public enum General { AVAILABLE, NOT_ENROLLED, NO_HARDWARE, TEMPORARY, UNKNOWN, ERROR }

    public interface Probe {
        State feature();
        State sensor();
        State enrolled();
        State integration();
        General strong();
        General weak();
        default State keyPolicy() { return State.UNKNOWN; }
        default State faceFeature() { return State.NO; }
        default State irisFeature() { return State.NO; }
        default State vendorFingerprintOnly() { return State.NO; }
    }

    public final String hardware, enrollment, authentication, mode, strength, generalStrong, generalWeak;
    public final String hardwareEvidence, sensorAccess, integration, keyPolicy;
    public final String faceFeature, irisFeature, vendorFingerprintOnly, modalityEvidence;
    public final boolean multiBiometricHardware;

    private FingerprintCapabilities(String hardware, String enrollment, String authentication, String mode,
                                    String strength, String strong, String weak, String evidence,
                                    String sensorAccess, String integration, String keyPolicy,
                                    String faceFeature, String irisFeature, String vendorFingerprintOnly,
                                    String modalityEvidence, boolean multiBiometricHardware) {
        this.hardware = hardware;
        this.enrollment = enrollment;
        this.authentication = authentication;
        this.mode = mode;
        this.strength = strength;
        this.generalStrong = strong;
        this.generalWeak = weak;
        this.hardwareEvidence = evidence;
        this.sensorAccess = sensorAccess;
        this.integration = integration;
        this.keyPolicy = keyPolicy;
        this.faceFeature = faceFeature;
        this.irisFeature = irisFeature;
        this.vendorFingerprintOnly = vendorFingerprintOnly;
        this.modalityEvidence = modalityEvidence;
        this.multiBiometricHardware = multiBiometricHardware;
    }

    private static State read(java.util.function.Supplier<State> query) {
        try { State value = query.get(); return value == null ? State.UNKNOWN : value; }
        catch (RuntimeException e) { return State.ERROR; }
    }

    private static General readGeneral(java.util.function.Supplier<General> query) {
        try { General value = query.get(); return value == null ? General.UNKNOWN : value; }
        catch (RuntimeException e) { return General.ERROR; }
    }

    public static FingerprintCapabilities inspect(Probe probe) {
        State feature = read(probe::feature);
        State sensor = read(probe::sensor);
        State enrolled = read(probe::enrolled);
        State integration = read(probe::integration);
        General strong = readGeneral(probe::strong);
        General weak = readGeneral(probe::weak);
        State faceFeature = read(probe::faceFeature);
        State irisFeature = read(probe::irisFeature);
        State vendorFingerprintOnly = read(probe::vendorFingerprintOnly);

        boolean hasOtherBiometricHardware = faceFeature == State.YES || irisFeature == State.YES;
        boolean otherHardwareUnknown = faceFeature == State.UNKNOWN || faceFeature == State.ERROR
                || irisFeature == State.UNKNOWN || irisFeature == State.ERROR;
        boolean vendorGuaranteed = vendorFingerprintOnly == State.YES;
        boolean dedicatedFingerprintOnly = !hasOtherBiometricHardware && !otherHardwareUnknown;

        String hardware;
        if (feature == State.YES || sensor == State.YES) hardware = "available";
        else if (feature == State.ERROR || sensor == State.ERROR) hardware = "error";
        else if (feature == State.NO && sensor == State.NO) hardware = "unavailable";
        else hardware = "unknown";

        String enrollment = enrolled == State.YES ? "enrolled"
                : enrolled == State.NO ? "not-enrolled"
                : enrolled == State.ERROR ? "error"
                : "unknown";

        State keyPolicy = sensor == State.YES && enrolled == State.YES && integration == State.YES
                && strong != General.NOT_ENROLLED && strong != General.NO_HARDWARE && strong != General.TEMPORARY
                ? read(probe::keyPolicy) : State.UNKNOWN;

        String auth;
        String mode = "none";
        String modalityEvidence = EVIDENCE_NONE;

        if (integration == State.ERROR || integration == State.NO) {
            auth = "integration-error";
        } else if (hardware.equals("unavailable")) {
            auth = strong == General.AVAILABLE || weak == General.AVAILABLE ? "general-only" : "unavailable";
            if (auth.equals("general-only")) {
                mode = "general-biometric";
                modalityEvidence = EVIDENCE_GENERAL_BIOMETRIC;
            }
        } else if (hardware.equals("error") || enrollment.equals("error")) {
            auth = "unknown";
        } else if (enrollment.equals("not-enrolled")) {
            auth = "unavailable";
        } else if (sensor == State.NO && hardware.equals("available")) {
            auth = "temporarily-unavailable";
        } else if (sensor == State.YES && enrolled == State.YES && integration == State.YES) {
            if (strong == General.NOT_ENROLLED || strong == General.NO_HARDWARE) {
                auth = weak == General.AVAILABLE ? "general-only" : "unavailable";
                if (auth.equals("general-only")) {
                    mode = "general-biometric";
                    modalityEvidence = EVIDENCE_GENERAL_BIOMETRIC;
                }
            } else if (strong == General.TEMPORARY) {
                auth = "temporarily-unavailable";
            } else if (keyPolicy == State.NO) {
                auth = "unavailable";
            } else if (keyPolicy == State.ERROR) {
                auth = "integration-error";
            } else if (keyPolicy != State.YES) {
                auth = "unknown";
            } else if (!vendorGuaranteed && !dedicatedFingerprintOnly) {
                // Multi-biometric device (fingerprint + face/iris) or unknown face/iris status:
                // Android BIOMETRIC_STRONG cannot guarantee fingerprint-only authentication.
                auth = "general-only";
                mode = "general-biometric";
                modalityEvidence = hasOtherBiometricHardware
                        ? EVIDENCE_MULTI_BIOMETRIC
                        : EVIDENCE_GENERAL_BIOMETRIC;
            } else {
                // Dedicated fingerprint-only hardware or verified vendor provider with
                // hardware-backed per-operation Keystore AUTH_BIOMETRIC_STRONG key.
                auth = "available";
                mode = "fingerprint-only";
                modalityEvidence = vendorGuaranteed
                        ? EVIDENCE_VENDOR_FINGERPRINT
                        : EVIDENCE_DEDICATED_FINGERPRINT;
            }
        } else if (strong == General.AVAILABLE || weak == General.AVAILABLE) {
            auth = "general-only";
            mode = "general-biometric";
            modalityEvidence = hasOtherBiometricHardware
                    ? EVIDENCE_MULTI_BIOMETRIC
                    : EVIDENCE_GENERAL_BIOMETRIC;
        } else if (strong == General.TEMPORARY || weak == General.TEMPORARY) {
            auth = "temporarily-unavailable";
        } else {
            auth = "unknown";
        }

        return new FingerprintCapabilities(
                hardware,
                enrollment,
                auth,
                mode,
                "unknown",
                strong.name(),
                weak.name(),
                feature.name(),
                sensor.name(),
                integration.name(),
                keyPolicy.name(),
                faceFeature.name(),
                irisFeature.name(),
                vendorFingerprintOnly.name(),
                modalityEvidence,
                hasOtherBiometricHardware
        );
    }

    public boolean isStrictFingerprintOnlyAvailable() {
        return "available".equals(authentication) && "fingerprint-only".equals(mode);
    }
}
