package com.school.attendance.biometrics.enrollment;

/** Controlled platform observations. These tests do not simulate a successful biometric prompt. */
public final class FingerprintCapabilitiesTest {
    private static final class Probe implements FingerprintCapabilities.Probe {
        FingerprintCapabilities.State feature, sensor, enrolled, integration;
        FingerprintCapabilities.General strong, weak;
        boolean failEnrollment;
        FingerprintCapabilities.State keyPolicy = FingerprintCapabilities.State.YES;
        int enrollmentCalls;
        Probe(String f, String s, String e, String i, String strong, String weak) {
            feature = FingerprintCapabilities.State.valueOf(f);
            sensor = FingerprintCapabilities.State.valueOf(s);
            enrolled = FingerprintCapabilities.State.valueOf(e);
            integration = FingerprintCapabilities.State.valueOf(i);
            this.strong = FingerprintCapabilities.General.valueOf(strong);
            this.weak = FingerprintCapabilities.General.valueOf(weak);
        }
        public FingerprintCapabilities.State feature() { return feature; }
        public FingerprintCapabilities.State sensor() { return sensor; }
        public FingerprintCapabilities.State enrolled() {
            enrollmentCalls++;
            if (failEnrollment) throw new SecurityException();
            return enrolled;
        }
        public FingerprintCapabilities.State integration() { return integration; }
        public FingerprintCapabilities.State keyPolicy() { return keyPolicy; }
        public FingerprintCapabilities.General strong() { return strong; }
        public FingerprintCapabilities.General weak() { return weak; }
    }
    private static void check(Probe p, String hardware, String enrollment, String auth, String mode) {
        FingerprintCapabilities c = FingerprintCapabilities.inspect(p);
        if (!hardware.equals(c.hardware) || !enrollment.equals(c.enrollment)
                || !auth.equals(c.authentication) || !mode.equals(c.mode)
                || !"unknown".equals(c.strength) || p.enrollmentCalls != 1) {
            throw new AssertionError(c.hardware + "/" + c.enrollment + "/" + c.authentication + "/" + c.mode);
        }
    }
    public static void main(String[] args) {
        check(new Probe("YES","YES","YES","YES","AVAILABLE","AVAILABLE"),
                "available","enrolled","available","fingerprint-only");
        check(new Probe("YES","YES","NO","YES","AVAILABLE","AVAILABLE"),
                "available","not-enrolled","unavailable","none");
        check(new Probe("NO","NO","UNKNOWN","YES","AVAILABLE","AVAILABLE"),
                "unavailable","unknown","general-only","general-biometric");
        check(new Probe("UNKNOWN","UNKNOWN","UNKNOWN","UNKNOWN","AVAILABLE","AVAILABLE"),
                "unknown","unknown","general-only","general-biometric");
        check(new Probe("YES","YES","YES","ERROR","AVAILABLE","AVAILABLE"),
                "available","enrolled","integration-error","none");
        check(new Probe("YES","NO","UNKNOWN","YES","TEMPORARY","AVAILABLE"),
                "available","unknown","temporarily-unavailable","none");
        check(new Probe("YES","YES","YES","YES","NOT_ENROLLED","AVAILABLE"),
                "available","enrolled","general-only","general-biometric");
        Probe noKey = new Probe("YES","YES","YES","YES","AVAILABLE","AVAILABLE");
        noKey.keyPolicy = FingerprintCapabilities.State.NO;
        check(noKey, "available","enrolled","unavailable","none");
        Probe keyError = new Probe("YES","YES","YES","YES","AVAILABLE","AVAILABLE");
        keyError.keyPolicy = FingerprintCapabilities.State.ERROR;
        check(keyError, "available","enrolled","integration-error","none");
        Probe error = new Probe("ERROR","ERROR","UNKNOWN","YES","UNKNOWN","UNKNOWN");
        error.failEnrollment = true;
        check(error, "error","error","unknown","none");
        check(new Probe("NO","YES","YES","YES","UNKNOWN","UNKNOWN"),
                "available","enrolled","available","fingerprint-only");
        System.out.println("PASS: independent fingerprint capability observations");
    }
}
