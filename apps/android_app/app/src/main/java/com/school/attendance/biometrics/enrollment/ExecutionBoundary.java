package com.school.attendance.biometrics.enrollment;

/**
 * Identifies the privilege boundary that actually executes a fingerprint enrollment stage.
 *
 * <p>Distinguishes conceptual/internal hardware operations from operations exposed to standard
 * application developers.
 */
public enum ExecutionBoundary {
    /** Callable by an unprivileged application through a documented public OS or vendor SDK API. */
    APP_EXPOSED,

    /** Initiated by delegating to the OS biometric subsystem; internal steps remain OS-controlled. */
    OS_DELEGATED,

    /** Executes inside the Biometrics HAL, kernel/vendor driver, or a privileged system service. */
    HAL_OR_VENDOR_DRIVER,

    /** Executes strictly inside the Trusted Execution Environment (TEE) or StrongBox Secure Element. */
    TEE_OR_STRONGBOX
}
