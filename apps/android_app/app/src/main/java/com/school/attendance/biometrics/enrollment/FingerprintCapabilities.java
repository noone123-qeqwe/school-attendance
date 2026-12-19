package com.school.attendance.biometrics.enrollment;

/** Evaluates independent platform observations. No biometric samples or identifiers are collected. */
public final class FingerprintCapabilities {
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
    }

    public final String hardware, enrollment, authentication, mode, strength, generalStrong, generalWeak;
    public final String hardwareEvidence, sensorAccess, integration, keyPolicy;
    private FingerprintCapabilities(String hardware, String enrollment, String authentication, String mode,
                                    String strength, String strong, String weak, String evidence,
                                    String sensorAccess, String integration, String keyPolicy) {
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
        String hardware;
        if (feature == State.YES || sensor == State.YES) hardware = "available";
        else if (feature == State.ERROR || sensor == State.ERROR) hardware = "error";
        else if (feature == State.NO && sensor == State.NO) hardware = "unavailable";
        else hardware = "unknown";
        String enrollment = enrolled == State.YES ? "enrolled" : enrolled == State.NO ? "not-enrolled"
                : enrolled == State.ERROR ? "error" : "unknown";
        State keyPolicy = sensor == State.YES && enrolled == State.YES && integration == State.YES
                && strong != General.NOT_ENROLLED && strong != General.NO_HARDWARE && strong != General.TEMPORARY
                ? read(probe::keyPolicy) : State.UNKNOWN;
        String auth, mode = "none";
        if (integration == State.ERROR || integration == State.NO) auth = "integration-error";
        else if (hardware.equals("unavailable")) {
            auth = strong == General.AVAILABLE || weak == General.AVAILABLE ? "general-only" : "unavailable";
            if (auth.equals("general-only")) mode = "general-biometric";
        }
        else if (hardware.equals("error") || enrollment.equals("error")) auth = "unknown";
        else if (enrollment.equals("not-enrolled")) auth = "unavailable";
        else if (sensor == State.NO && hardware.equals("available")) auth = "temporarily-unavailable";
        else if (sensor == State.YES && enrolled == State.YES && integration == State.YES) {
            if (strong == General.NOT_ENROLLED || strong == General.NO_HARDWARE) {
                auth = weak == General.AVAILABLE ? "general-only" : "unavailable";
                if (auth.equals("general-only")) mode = "general-biometric";
            } else if (strong == General.TEMPORARY) auth = "temporarily-unavailable";
            else if (keyPolicy == State.NO) auth = "unavailable";
            else if (keyPolicy == State.ERROR) auth = "integration-error";
            else if (keyPolicy != State.YES) auth = "unknown";
            else {
                // General strength never establishes fingerprint strength. The per-operation
                // fingerprint CryptoObject must succeed before authentication is accepted.
                auth = "available";
                mode = "fingerprint-only";
            }
        } else if (strong == General.AVAILABLE || weak == General.AVAILABLE) {
            auth = "general-only";
            mode = "general-biometric";
        } else if (strong == General.TEMPORARY || weak == General.TEMPORARY) auth = "temporarily-unavailable";
        else auth = "unknown";
        return new FingerprintCapabilities(hardware, enrollment, auth, mode, "unknown",
                strong.name(), weak.name(), feature.name(), sensor.name(), integration.name(), keyPolicy.name());
    }
}
