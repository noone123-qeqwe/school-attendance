package com.school.attendance.biometrics.enrollment;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;
import java.util.Objects;

/**
 * Immutable technical specification for a single stage inside a fingerprint enrollment workflow.
 */
public final class EnrollmentStageSpec {
    private final int order;
    private final String code;
    private final String title;
    private final String summary;
    private final ExecutionBoundary boundary;
    private final List<String> operations;
    private final boolean requiresHardwareSignal;

    public EnrollmentStageSpec(
            int order,
            String code,
            String title,
            String summary,
            ExecutionBoundary boundary,
            List<String> operations,
            boolean requiresHardwareSignal) {
        if (order <= 0) {
            throw new IllegalArgumentException("Stage order must be positive.");
        }
        this.order = order;
        this.code = Objects.requireNonNull(code, "code");
        this.title = Objects.requireNonNull(title, "title");
        this.summary = Objects.requireNonNull(summary, "summary");
        this.boundary = Objects.requireNonNull(boundary, "boundary");
        this.operations = Collections.unmodifiableList(new ArrayList<>(
                operations != null ? operations : Collections.<String>emptyList()));
        this.requiresHardwareSignal = requiresHardwareSignal;
    }

    public int getOrder() {
        return order;
    }

    public String getCode() {
        return code;
    }

    public String getTitle() {
        return title;
    }

    public String getSummary() {
        return summary;
    }

    public ExecutionBoundary getBoundary() {
        return boundary;
    }

    public List<String> getOperations() {
        return operations;
    }

    public boolean requiresHardwareSignal() {
        return requiresHardwareSignal;
    }
}
