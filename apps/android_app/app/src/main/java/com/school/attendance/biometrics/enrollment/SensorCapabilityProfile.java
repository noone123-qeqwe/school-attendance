package com.school.attendance.biometrics.enrollment;

import java.util.Objects;

/**
 * Immutable description of fingerprint hardware and privilege capabilities reported by a
 * {@link TrustedBiometricSubsystem}.
 */
public final class SensorCapabilityProfile {

    public enum BiometricStrength {
        STRONG_CLASS_3,
        WEAK_CLASS_2,
        CONVENIENCE_CLASS_1,
        NONE,
        UNKNOWN
    }

    private final FingerprintSensorTechnology technology;
    private final String nativeAcquisitionMethod;
    private final String sensorId;
    private final boolean hardwarePresent;
    private final boolean hasEnrolledBiometrics;
    private final BiometricStrength biometricStrength;
    private final boolean disclosedByPlatform;
    private final boolean exposesRawAcquisition;
    private final boolean exposesQualityFeedback;
    private final boolean exposesMultiSampleEnrollment;
    private final boolean supportsHardwareBackedKey;
    private final EnrollmentErrorCode availabilityError;
    private final String vendorName;
    private final String modelName;
    private final String disclosureNote;

    private SensorCapabilityProfile(Builder builder) {
        this.technology = Objects.requireNonNull(builder.technology, "technology");
        this.nativeAcquisitionMethod = builder.nativeAcquisitionMethod;
        this.sensorId = builder.sensorId;
        this.hardwarePresent = builder.hardwarePresent;
        this.hasEnrolledBiometrics = builder.hasEnrolledBiometrics;
        this.biometricStrength = Objects.requireNonNull(builder.biometricStrength, "biometricStrength");
        this.disclosedByPlatform = builder.disclosedByPlatform;
        this.exposesRawAcquisition = builder.exposesRawAcquisition;
        this.exposesQualityFeedback = builder.exposesQualityFeedback;
        this.exposesMultiSampleEnrollment = builder.exposesMultiSampleEnrollment;
        this.supportsHardwareBackedKey = builder.supportsHardwareBackedKey;
        this.availabilityError = builder.availabilityError;
        this.vendorName = builder.vendorName;
        this.modelName = builder.modelName;
        this.disclosureNote = builder.disclosureNote;
    }

    public static Builder builder(FingerprintSensorTechnology technology) {
        return new Builder(technology);
    }

    public FingerprintSensorTechnology getTechnology() {
        return technology;
    }

    public String getNativeAcquisitionMethod() {
        return nativeAcquisitionMethod;
    }

    public String getSensorId() {
        return sensorId;
    }

    public boolean isHardwarePresent() {
        return hardwarePresent;
    }

    public boolean hasEnrolledBiometrics() {
        return hasEnrolledBiometrics;
    }

    public BiometricStrength getBiometricStrength() {
        return biometricStrength;
    }

    public boolean isDisclosedByPlatform() {
        return disclosedByPlatform;
    }

    public boolean exposesRawAcquisition() {
        return exposesRawAcquisition;
    }

    public boolean exposesQualityFeedback() {
        return exposesQualityFeedback;
    }

    public boolean exposesMultiSampleEnrollment() {
        return exposesMultiSampleEnrollment;
    }

    public boolean supportsHardwareBackedKey() {
        return supportsHardwareBackedKey;
    }

    public EnrollmentErrorCode getAvailabilityError() {
        return availabilityError;
    }

    public String getVendorName() {
        return vendorName;
    }

    public String getModelName() {
        return modelName;
    }

    public String getDisclosureNote() {
        return disclosureNote;
    }

    /**
     * Serializes non-sensitive capability metadata as JSON without requiring {@code org.json}.
     */
    public String toJsonString() {
        StringBuilder sb = new StringBuilder(256);
        sb.append('{');
        sb.append("\"technology\":").append(jsonString(technology.name())).append(',');
        sb.append("\"technology_label\":").append(jsonString(technology.getDisplayName())).append(',');
        sb.append("\"native_acquisition_method\":").append(jsonNullable(nativeAcquisitionMethod)).append(',');
        sb.append("\"sensor_id\":").append(jsonNullable(sensorId)).append(',');
        sb.append("\"hardware_present\":").append(hardwarePresent).append(',');
        sb.append("\"has_enrolled_biometrics\":").append(hasEnrolledBiometrics).append(',');
        sb.append("\"biometric_strength\":").append(jsonString(biometricStrength.name())).append(',');
        sb.append("\"disclosed_by_platform\":").append(disclosedByPlatform).append(',');
        sb.append("\"exposes_raw_acquisition\":").append(exposesRawAcquisition).append(',');
        sb.append("\"exposes_quality_feedback\":").append(exposesQualityFeedback).append(',');
        sb.append("\"exposes_multi_sample_enrollment\":").append(exposesMultiSampleEnrollment).append(',');
        sb.append("\"supports_hardware_backed_key\":").append(supportsHardwareBackedKey).append(',');
        sb.append("\"availability_error\":").append(availabilityError != null ? jsonString(availabilityError.name()) : "null").append(',');
        sb.append("\"disclosure_note\":").append(jsonNullable(disclosureNote));
        sb.append('}');
        return sb.toString();
    }

    private static String jsonNullable(String value) {
        return value == null ? "null" : jsonString(value);
    }

    private static String jsonString(String value) {
        StringBuilder out = new StringBuilder(value.length() + 2);
        out.append('"');
        for (int i = 0; i < value.length(); i++) {
            char c = value.charAt(i);
            switch (c) {
                case '"': out.append("\\\""); break;
                case '\\': out.append("\\\\"); break;
                case '\b': out.append("\\b"); break;
                case '\f': out.append("\\f"); break;
                case '\n': out.append("\\n"); break;
                case '\r': out.append("\\r"); break;
                case '\t': out.append("\\t"); break;
                default:
                    if (c < 0x20) {
                        out.append(String.format("\\u%04x", (int) c));
                    } else {
                        out.append(c);
                    }
                    break;
            }
        }
        out.append('"');
        return out.toString();
    }

    public static final class Builder {
        private final FingerprintSensorTechnology technology;
        private String nativeAcquisitionMethod;
        private String sensorId;
        private boolean hardwarePresent;
        private boolean hasEnrolledBiometrics;
        private BiometricStrength biometricStrength = BiometricStrength.UNKNOWN;
        private boolean disclosedByPlatform;
        private boolean exposesRawAcquisition;
        private boolean exposesQualityFeedback;
        private boolean exposesMultiSampleEnrollment;
        private boolean supportsHardwareBackedKey;
        private EnrollmentErrorCode availabilityError;
        private String vendorName;
        private String modelName;
        private String disclosureNote;

        private Builder(FingerprintSensorTechnology technology) {
            this.technology = technology;
        }

        public Builder nativeAcquisitionMethod(String value) { this.nativeAcquisitionMethod = value; return this; }
        public Builder sensorId(String value) { this.sensorId = value; return this; }
        public Builder hardwarePresent(boolean value) { this.hardwarePresent = value; return this; }
        public Builder hasEnrolledBiometrics(boolean value) { this.hasEnrolledBiometrics = value; return this; }
        public Builder biometricStrength(BiometricStrength value) { this.biometricStrength = value; return this; }
        public Builder disclosedByPlatform(boolean value) { this.disclosedByPlatform = value; return this; }
        public Builder exposesRawAcquisition(boolean value) { this.exposesRawAcquisition = value; return this; }
        public Builder exposesQualityFeedback(boolean value) { this.exposesQualityFeedback = value; return this; }
        public Builder exposesMultiSampleEnrollment(boolean value) { this.exposesMultiSampleEnrollment = value; return this; }
        public Builder supportsHardwareBackedKey(boolean value) { this.supportsHardwareBackedKey = value; return this; }
        public Builder availabilityError(EnrollmentErrorCode value) { this.availabilityError = value; return this; }
        public Builder vendorName(String value) { this.vendorName = value; return this; }
        public Builder modelName(String value) { this.modelName = value; return this; }
        public Builder disclosureNote(String value) { this.disclosureNote = value; return this; }

        public SensorCapabilityProfile build() {
            return new SensorCapabilityProfile(this);
        }
    }
}
