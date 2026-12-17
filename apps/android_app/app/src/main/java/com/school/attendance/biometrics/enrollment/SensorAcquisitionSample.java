package com.school.attendance.biometrics.enrollment;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.Objects;

/**
 * Opaque metadata for a hardware-acquired enrollment sample.
 *
 * <p>By design, this class never holds raw fingerprint images, capacitance arrays, acoustic
 * waveforms, minutiae vectors, or biometric templates. Any raw biometric payload must remain
 * strictly inside the trusted biometric subsystem and is referenced only by an opaque session-scoped
 * handle identifier.
 */
public final class SensorAcquisitionSample {
    private final int sequenceNumber;
    private final long capturedAtEpochMs;
    private final FingerprintSensorTechnology technology;
    private final EnrollmentQualityCode qualityCode;
    private final Integer qualityScore0To100;
    private final Integer coveragePercent;
    private final Integer remainingSamplesHint;
    private final List<String> missingRegions;
    private final String opaqueHandleId;
    private final String diagnosticCode;

    public SensorAcquisitionSample(
            int sequenceNumber,
            long capturedAtEpochMs,
            FingerprintSensorTechnology technology,
            EnrollmentQualityCode qualityCode,
            Integer qualityScore0To100,
            Integer coveragePercent,
            Integer remainingSamplesHint,
            List<String> missingRegions,
            String opaqueHandleId,
            String diagnosticCode) {
        if (sequenceNumber <= 0) {
            throw new IllegalArgumentException("sequenceNumber must be positive.");
        }
        if (qualityScore0To100 != null && (qualityScore0To100 < 0 || qualityScore0To100 > 100)) {
            throw new IllegalArgumentException("qualityScore0To100 must be between 0 and 100.");
        }
        if (coveragePercent != null && (coveragePercent < 0 || coveragePercent > 100)) {
            throw new IllegalArgumentException("coveragePercent must be between 0 and 100.");
        }
        if (remainingSamplesHint != null && remainingSamplesHint < 0) {
            throw new IllegalArgumentException("remainingSamplesHint must be non-negative.");
        }
        this.sequenceNumber = sequenceNumber;
        this.capturedAtEpochMs = capturedAtEpochMs;
        this.technology = Objects.requireNonNull(technology, "technology");
        this.qualityCode = Objects.requireNonNull(qualityCode, "qualityCode");
        this.qualityScore0To100 = qualityScore0To100;
        this.coveragePercent = coveragePercent;
        this.remainingSamplesHint = remainingSamplesHint;
        this.missingRegions = Collections.unmodifiableList(new ArrayList<>(
                missingRegions != null ? missingRegions : Collections.<String>emptyList()));
        this.opaqueHandleId = opaqueHandleId;
        this.diagnosticCode = diagnosticCode;
    }

    public int getSequenceNumber() {
        return sequenceNumber;
    }

    public long getCapturedAtEpochMs() {
        return capturedAtEpochMs;
    }

    public FingerprintSensorTechnology getTechnology() {
        return technology;
    }

    public EnrollmentQualityCode getQualityCode() {
        return qualityCode;
    }

    public Integer getQualityScore0To100() {
        return qualityScore0To100;
    }

    public Integer getCoveragePercent() {
        return coveragePercent;
    }

    public Integer getRemainingSamplesHint() {
        return remainingSamplesHint;
    }

    public List<String> getMissingRegions() {
        return missingRegions;
    }

    public String getOpaqueHandleId() {
        return opaqueHandleId;
    }

    public String getDiagnosticCode() {
        return diagnosticCode;
    }
}
