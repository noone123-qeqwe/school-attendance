package com.school.attendance.biometrics.enrollment;

/**
 * Controlled platform observations covering strict Android fingerprint-only rules.
 * These tests do not simulate a successful biometric prompt.
 */
public final class FingerprintCapabilitiesTest {
    private static final class Probe implements FingerprintCapabilities.Probe {
        FingerprintCapabilities.State feature, sensor, enrolled, integration;
        FingerprintCapabilities.General strong, weak;
        FingerprintCapabilities.State faceFeature = FingerprintCapabilities.State.NO;
        FingerprintCapabilities.State irisFeature = FingerprintCapabilities.State.NO;
        FingerprintCapabilities.State vendorFingerprintOnly = FingerprintCapabilities.State.NO;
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
        public FingerprintCapabilities.State faceFeature() { return faceFeature; }
        public FingerprintCapabilities.State irisFeature() { return irisFeature; }
        public FingerprintCapabilities.State vendorFingerprintOnly() { return vendorFingerprintOnly; }
    }

    private static void check(Probe p, String hardware, String enrollment, String auth, String mode, String evidence) {
        FingerprintCapabilities c = FingerprintCapabilities.inspect(p);
        if (!hardware.equals(c.hardware) || !enrollment.equals(c.enrollment)
                || !auth.equals(c.authentication) || !mode.equals(c.mode)
                || !evidence.equals(c.modalityEvidence)
                || !"unknown".equals(c.strength) || p.enrollmentCalls != 1) {
            throw new AssertionError(c.hardware + "/" + c.enrollment + "/" + c.authentication
                    + "/" + c.mode + "/" + c.modalityEvidence);
        }
    }

    public static void main(String[] args) {
        // 1. Dedicated fingerprint-only Android device (no face, no iris, Keystore strong key OK)
        check(new Probe("YES", "YES", "YES", "YES", "AVAILABLE", "AVAILABLE"),
                "available", "enrolled", "available", "fingerprint-only",
                FingerprintCapabilities.EVIDENCE_DEDICATED_FINGERPRINT);

        // 2. Dual-biometric Android device (fingerprint + face, no vendor override) -> MUST disable fingerprint-only!
        Probe dualFace = new Probe("YES", "YES", "YES", "YES", "AVAILABLE", "AVAILABLE");
        dualFace.faceFeature = FingerprintCapabilities.State.YES;
        check(dualFace, "available", "enrolled", "general-only", "general-biometric",
                FingerprintCapabilities.EVIDENCE_MULTI_BIOMETRIC);

        // 3. Dual-biometric Android device (fingerprint + iris, no vendor override) -> MUST disable fingerprint-only!
        Probe dualIris = new Probe("YES", "YES", "YES", "YES", "AVAILABLE", "AVAILABLE");
        dualIris.irisFeature = FingerprintCapabilities.State.YES;
        check(dualIris, "available", "enrolled", "general-only", "general-biometric",
                FingerprintCapabilities.EVIDENCE_MULTI_BIOMETRIC);

        // 4. Dual-biometric Android device WITH verified vendor fingerprint-only provider -> allowed
        Probe vendorDual = new Probe("YES", "YES", "YES", "YES", "AVAILABLE", "AVAILABLE");
        vendorDual.faceFeature = FingerprintCapabilities.State.YES;
        vendorDual.vendorFingerprintOnly = FingerprintCapabilities.State.YES;
        check(vendorDual, "available", "enrolled", "available", "fingerprint-only",
                FingerprintCapabilities.EVIDENCE_VENDOR_FINGERPRINT);

        // 5. Unknown face hardware status without vendor override -> fail closed to general-only
        Probe unknownFace = new Probe("YES", "YES", "YES", "YES", "AVAILABLE", "AVAILABLE");
        unknownFace.faceFeature = FingerprintCapabilities.State.UNKNOWN;
        check(unknownFace, "available", "enrolled", "general-only", "general-biometric",
                FingerprintCapabilities.EVIDENCE_GENERAL_BIOMETRIC);

        // 6. Fingerprint hardware present, not enrolled
        check(new Probe("YES", "YES", "NO", "YES", "AVAILABLE", "AVAILABLE"),
                "available", "not-enrolled", "unavailable", "none",
                FingerprintCapabilities.EVIDENCE_NONE);

        // 7. Device without fingerprint hardware (face-only / no fingerprint)
        check(new Probe("NO", "NO", "UNKNOWN", "YES", "AVAILABLE", "AVAILABLE"),
                "unavailable", "unknown", "general-only", "general-biometric",
                FingerprintCapabilities.EVIDENCE_GENERAL_BIOMETRIC);

        // 8. Device with no biometric hardware at all
        check(new Probe("NO", "NO", "UNKNOWN", "YES", "NO_HARDWARE", "NO_HARDWARE"),
                "unavailable", "unknown", "unavailable", "none",
                FingerprintCapabilities.EVIDENCE_NONE);

        // 9. Unknown hardware with general biometric available
        check(new Probe("UNKNOWN", "UNKNOWN", "UNKNOWN", "UNKNOWN", "AVAILABLE", "AVAILABLE"),
                "unknown", "unknown", "general-only", "general-biometric",
                FingerprintCapabilities.EVIDENCE_GENERAL_BIOMETRIC);

        // 10. Integration error
        check(new Probe("YES", "YES", "YES", "ERROR", "AVAILABLE", "AVAILABLE"),
                "available", "enrolled", "integration-error", "none",
                FingerprintCapabilities.EVIDENCE_NONE);

        // 11. Temporarily unavailable sensor
        check(new Probe("YES", "NO", "UNKNOWN", "YES", "TEMPORARY", "AVAILABLE"),
                "available", "unknown", "temporarily-unavailable", "none",
                FingerprintCapabilities.EVIDENCE_NONE);

        // 12. Weak biometric only (BIOMETRIC_STRONG not enrolled)
        check(new Probe("YES", "YES", "YES", "YES", "NOT_ENROLLED", "AVAILABLE"),
                "available", "enrolled", "general-only", "general-biometric",
                FingerprintCapabilities.EVIDENCE_GENERAL_BIOMETRIC);

        // 13. Hardware-backed Keystore policy unsupported
        Probe noKey = new Probe("YES", "YES", "YES", "YES", "AVAILABLE", "AVAILABLE");
        noKey.keyPolicy = FingerprintCapabilities.State.NO;
        check(noKey, "available", "enrolled", "unavailable", "none",
                FingerprintCapabilities.EVIDENCE_NONE);

        // 14. Keystore policy probe error
        Probe keyError = new Probe("YES", "YES", "YES", "YES", "AVAILABLE", "AVAILABLE");
        keyError.keyPolicy = FingerprintCapabilities.State.ERROR;
        check(keyError, "available", "enrolled", "integration-error", "none",
                FingerprintCapabilities.EVIDENCE_NONE);

        // 15. Probe exception handling
        Probe error = new Probe("ERROR", "ERROR", "UNKNOWN", "YES", "UNKNOWN", "UNKNOWN");
        error.failEnrollment = true;
        check(error, "error", "error", "unknown", "none",
                FingerprintCapabilities.EVIDENCE_NONE);

        System.out.println("PASS: strict Android fingerprint capability matrix (15/15 cases)");
    }
}
