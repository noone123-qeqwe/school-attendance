package com.school.attendance.biometrics.enrollment;

/**
 * Hardware-reported quality and acquisition feedback classifications.
 */
public enum EnrollmentQualityCode {
    GOOD,
    FINGER_NOT_DETECTED,
    INCOMPLETE_ACQUISITION,
    POOR_QUALITY,
    INSUFFICIENT_COVERAGE,
    SENSOR_DIRTY,
    MOVEMENT_TOO_FAST,
    MOVEMENT_TOO_SLOW,
    ILLUMINATION_INCONSISTENT,
    ACOUSTIC_COUPLING_WEAK,
    MOISTURE_OR_INTERFERENCE,
    VENDOR_SPECIFIC;

    public boolean isAcceptable() {
        return this == GOOD;
    }
}
