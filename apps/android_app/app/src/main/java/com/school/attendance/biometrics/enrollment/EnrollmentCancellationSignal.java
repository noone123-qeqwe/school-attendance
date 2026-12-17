package com.school.attendance.biometrics.enrollment;

import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * Lightweight, platform-neutral cancellation signal used to interrupt an active enrollment session.
 */
public final class EnrollmentCancellationSignal {
    private final AtomicBoolean canceled = new AtomicBoolean(false);
    private final List<Runnable> listeners = new ArrayList<>();

    public boolean isCanceled() {
        return canceled.get();
    }

    public void cancel() {
        if (!canceled.compareAndSet(false, true)) {
            return;
        }
        List<Runnable> snapshot;
        synchronized (listeners) {
            snapshot = new ArrayList<>(listeners);
            listeners.clear();
        }
        for (Runnable listener : snapshot) {
            try {
                listener.run();
            } catch (RuntimeException ignored) {
                // Cancellation propagation must never throw into callers.
            }
        }
    }

    public void setOnCancelListener(Runnable listener) {
        if (listener == null) return;
        boolean runNow;
        synchronized (listeners) {
            runNow = canceled.get();
            if (!runNow) {
                listeners.add(listener);
            }
        }
        if (runNow) {
            listener.run();
        }
    }

    public void throwIfCanceled() throws BiometricSubsystemException {
        if (canceled.get()) {
            throw new BiometricSubsystemException(
                    EnrollmentErrorCode.ENROLLMENT_INTERRUPTED,
                    "Fingerprint enrollment was interrupted before completion.",
                    true,
                    null);
        }
    }
}
