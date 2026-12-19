"""Conservative CPU thread calibration for the single-threaded face worker."""

import math
import os
import statistics
import time


def cpu_capacity(quota=None):
    """Bound thread candidates by both the container quota and CPU affinity."""
    try:
        available = len(os.sched_getaffinity(0))
    except (AttributeError, OSError):
        available = os.cpu_count() or 1
    if quota is not None and math.isfinite(quota):
        available = min(available, max(1, math.floor(quota)))
    return max(1, min(2, available))


def select_cpu_threads(set_threads, run, equal, capacity, clock=time.perf_counter):
    """Use two threads only if synthetic outputs agree exactly and timings improve.

    The caller must serialize this operation with all OpenCV work because its
    thread setting is process-wide. Failure always restores the one-thread path.
    """
    selected = 1
    report = {"threads": 1, "reason": "capacity"}
    try:
        set_threads(1)
        if capacity < 2:
            return report
        baseline = run()
        set_threads(2)
        if not equal(baseline, run()):
            report["reason"] = "output_mismatch"
            return report
        times = {1: [], 2: []}
        # Alternate the order to reduce the effect of warmup and load drift.
        for index in range(5):
            for threads in ((1, 2) if index % 2 == 0 else (2, 1)):
                set_threads(threads)
                start = clock()
                output = run()
                times[threads].append(clock() - start)
                if not equal(baseline, output):
                    report["reason"] = "output_mismatch"
                    return report
        medians = {t: statistics.median(v) for t, v in times.items()}
        tails = {t: max(v) for t, v in times.items()}
        report["median_ms"] = {str(t): round(v * 1000, 2) for t, v in medians.items()}
        if medians[2] <= medians[1] * .85 and tails[2] <= tails[1] * 1.10:
            selected = 2
            report["reason"] = "faster"
        else:
            report["reason"] = "insufficient_improvement"
        report["threads"] = selected
        return report
    except Exception:
        report["reason"] = "calibration_failed"
        return report
    finally:
        set_threads(selected)
