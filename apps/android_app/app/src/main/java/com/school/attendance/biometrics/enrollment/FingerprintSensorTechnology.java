package com.school.attendance.biometrics.enrollment;

/**
 * Supported fingerprint transducer technologies.
 *
 * <p>{@link #UNKNOWN_OR_UNDISCLOSED} must be used whenever the host operating system does not
 * disclose the underlying sensor hardware to unprivileged applications (for example, standard
 * Android public {@code BiometricManager} APIs). Callers must not guess sensor technology from
 * device brand or model strings.
 */
public enum FingerprintSensorTechnology {
    CAPACITIVE("Capacitive"),
    OPTICAL_IN_DISPLAY("Optical In-Display"),
    ULTRASONIC_IN_DISPLAY("Ultrasonic In-Display"),
    OPTICAL_SURFACE("Optical Surface"),
    OTHER("Other Supported Sensor"),
    UNKNOWN_OR_UNDISCLOSED("Undisclosed by Platform");

    private final String displayName;

    FingerprintSensorTechnology(String displayName) {
        this.displayName = displayName;
    }

    public String getDisplayName() {
        return displayName;
    }
}
