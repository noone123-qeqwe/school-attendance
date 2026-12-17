package com.school.attendance.biometrics.enrollment;

import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.os.Build;
import android.provider.Settings;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.biometric.BiometricManager;
import androidx.biometric.BiometricPrompt;

/**
 * Android public-SDK implementation of {@link TrustedBiometricSubsystem}.
 *
 * <p>Uses only documented, non-privileged Android APIs ({@link PackageManager#FEATURE_FINGERPRINT},
 * {@link BiometricManager}, {@link BiometricPrompt} error constants, and
 * {@link Settings#ACTION_BIOMETRIC_ENROLL} on API 30+).
 *
 * <p>On Android, sensor transducer type ({@code FingerprintSensorProperties}), raw sensor arrays,
 * optical HBM illumination, ultrasonic pulses, minutiae extraction, and template enrollment are
 * restricted to privileged system components ({@code MANAGE_FINGERPRINT} /
 * {@code USE_BIOMETRIC_INTERNAL}) and the TEE/StrongBox. This class strictly respects those
 * boundaries: it never uses hidden-API reflection, never guesses sensor technology from device
 * model names, and never fabricates fingerprint scans or templates.
 */
public final class AndroidPublicBiometricSubsystem implements TrustedBiometricSubsystem {

    private static final String ANDROID_SANDBOX_NOTE =
            "Android restricts raw fingerprint sensor acquisition, transducer-type disclosure "
                    + "(capacitive, optical, ultrasonic), illumination/pulse control, template generation, "
                    + "and secure enrollment to the OS Biometrics HAL and TEE/StrongBox. "
                    + "Unprivileged applications must delegate biometric enrollment to the OS subsystem "
                    + "and may only verify already-enrolled biometrics or bind hardware-backed cryptographic keys.";

    private final Context appContext;

    public AndroidPublicBiometricSubsystem(@NonNull Context context) {
        this.appContext = context.getApplicationContext();
    }

    @Override
    @NonNull
    public SensorCapabilityProfile probeCapabilities() {
        boolean featurePresent = false;
        try {
            PackageManager pm = appContext.getPackageManager();
            featurePresent = pm != null && pm.hasSystemFeature(PackageManager.FEATURE_FINGERPRINT);
        } catch (RuntimeException ignored) {
            featurePresent = false;
        }

        BiometricManager manager = BiometricManager.from(appContext);
        int strong = safeCanAuthenticate(manager, BiometricManager.Authenticators.BIOMETRIC_STRONG);
        int weak = safeCanAuthenticate(manager, BiometricManager.Authenticators.BIOMETRIC_WEAK);

        boolean hardwarePresent = featurePresent
                || (strong != BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE
                && strong != BiometricManager.BIOMETRIC_ERROR_UNSUPPORTED)
                || (weak != BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE
                && weak != BiometricManager.BIOMETRIC_ERROR_UNSUPPORTED);

        boolean hasEnrolled = strong == BiometricManager.BIOMETRIC_SUCCESS
                || weak == BiometricManager.BIOMETRIC_SUCCESS;

        SensorCapabilityProfile.BiometricStrength strength;
        if (strong == BiometricManager.BIOMETRIC_SUCCESS) {
            strength = SensorCapabilityProfile.BiometricStrength.STRONG_CLASS_3;
        } else if (weak == BiometricManager.BIOMETRIC_SUCCESS) {
            strength = SensorCapabilityProfile.BiometricStrength.WEAK_CLASS_2;
        } else if (!hardwarePresent) {
            strength = SensorCapabilityProfile.BiometricStrength.NONE;
        } else {
            strength = SensorCapabilityProfile.BiometricStrength.UNKNOWN;
        }

        EnrollmentErrorCode availabilityError = null;
        if (!hardwarePresent) {
            availabilityError = EnrollmentErrorCode.NO_HARDWARE;
        } else if (strong == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED
                && weak == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED) {
            availabilityError = EnrollmentErrorCode.SECURITY_UPDATE_REQUIRED;
        } else if (strong == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE
                && weak == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE) {
            availabilityError = EnrollmentErrorCode.HARDWARE_UNAVAILABLE;
        }

        return SensorCapabilityProfile.builder(FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED)
                .nativeAcquisitionMethod(null)
                .sensorId(null)
                .hardwarePresent(hardwarePresent)
                .hasEnrolledBiometrics(hasEnrolled)
                .biometricStrength(strength)
                .disclosedByPlatform(false)
                .exposesRawAcquisition(false)
                .exposesQualityFeedback(false)
                .exposesMultiSampleEnrollment(false)
                .supportsHardwareBackedKey(strong == BiometricManager.BIOMETRIC_SUCCESS)
                .availabilityError(availabilityError)
                .vendorName(Build.MANUFACTURER)
                .modelName(Build.MODEL)
                .disclosureNote(hardwarePresent
                        ? ANDROID_SANDBOX_NOTE
                        : "Android reports no fingerprint sensor hardware on this device.")
                .build();
    }

    @Override
    public SessionHandle beginEnrollmentSession(
            FingerprintSensorTechnology technology,
            EnrollmentCancellationSignal cancellation) throws BiometricSubsystemException {
        if (cancellation != null) {
            cancellation.throwIfCanceled();
        }
        SensorCapabilityProfile profile = probeCapabilities();
        if (profile.getAvailabilityError() != null) {
            throw new BiometricSubsystemException(
                    profile.getAvailabilityError(),
                    profile.getDisclosureNote(),
                    profile.getAvailabilityError().isPotentiallyRetryable(),
                    null);
        }
        throw new BiometricSubsystemException(
                EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX,
                ANDROID_SANDBOX_NOTE,
                false,
                null);
    }

    @Override
    public AcquisitionOutcome acquireNextSample(
            SessionHandle session,
            EnrollmentCancellationSignal cancellation) throws BiometricSubsystemException {
        throw new BiometricSubsystemException(
                EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX,
                ANDROID_SANDBOX_NOTE,
                false,
                null);
    }

    @Override
    public QualityAssessment evaluateSampleQuality(
            SessionHandle session,
            SensorAcquisitionSample sample) throws BiometricSubsystemException {
        throw new BiometricSubsystemException(
                EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX,
                ANDROID_SANDBOX_NOTE,
                false,
                null);
    }

    @Override
    public CoverageAssessment evaluateEnrollmentCoverage(SessionHandle session)
            throws BiometricSubsystemException {
        throw new BiometricSubsystemException(
                EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX,
                ANDROID_SANDBOX_NOTE,
                false,
                null);
    }

    @Override
    public EnrollmentConfirmation commitEnrollmentInTrustedEnvironment(SessionHandle session)
            throws BiometricSubsystemException {
        throw new BiometricSubsystemException(
                EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX,
                ANDROID_SANDBOX_NOTE,
                false,
                null);
    }

    @Override
    public void abortSession(SessionHandle session) {
        // No raw enrollment session is ever opened in the unprivileged Android sandbox.
    }

    /**
     * Builds the documented Android OS biometric enrollment delegation intent when supported
     * (API 30+), without embedding UI menu instructions. Returns {@code null} on older API levels
     * where {@link Settings#ACTION_BIOMETRIC_ENROLL} is unavailable.
     */
    @Nullable
    public static Intent createSystemEnrollmentIntent(@NonNull SensorCapabilityProfile profile) {
        if (!profile.isHardwarePresent() || Build.VERSION.SDK_INT < Build.VERSION_CODES.R) {
            return null;
        }
        Intent intent = new Intent(Settings.ACTION_BIOMETRIC_ENROLL);
        int allowed = profile.supportsHardwareBackedKey()
                ? android.hardware.biometrics.BiometricManager.Authenticators.BIOMETRIC_STRONG
                : android.hardware.biometrics.BiometricManager.Authenticators.BIOMETRIC_STRONG
                | android.hardware.biometrics.BiometricManager.Authenticators.BIOMETRIC_WEAK;
        intent.putExtra(Settings.EXTRA_BIOMETRIC_AUTHENTICATORS_ALLOWED, allowed);
        return intent;
    }

    /**
     * Maps {@link BiometricPrompt} authentication error codes to standardized enrollment/subsystem
     * error codes.
     */
    @NonNull
    public static EnrollmentErrorCode mapBiometricPromptError(int errorCode) {
        switch (errorCode) {
            case BiometricPrompt.ERROR_HW_NOT_PRESENT:
                return EnrollmentErrorCode.NO_HARDWARE;
            case BiometricPrompt.ERROR_HW_UNAVAILABLE:
                return EnrollmentErrorCode.HARDWARE_UNAVAILABLE;
            case BiometricPrompt.ERROR_UNABLE_TO_PROCESS:
                return EnrollmentErrorCode.POOR_QUALITY;
            case BiometricPrompt.ERROR_TIMEOUT:
                return EnrollmentErrorCode.TIMEOUT;
            case BiometricPrompt.ERROR_NO_SPACE:
                return EnrollmentErrorCode.STORAGE_FULL;
            case BiometricPrompt.ERROR_CANCELED:
            case BiometricPrompt.ERROR_USER_CANCELED:
            case BiometricPrompt.ERROR_NEGATIVE_BUTTON:
                return EnrollmentErrorCode.ENROLLMENT_INTERRUPTED;
            case BiometricPrompt.ERROR_LOCKOUT:
                return EnrollmentErrorCode.LOCKOUT;
            case BiometricPrompt.ERROR_LOCKOUT_PERMANENT:
                return EnrollmentErrorCode.LOCKOUT_PERMANENT;
            case BiometricPrompt.ERROR_SECURITY_UPDATE_REQUIRED:
                return EnrollmentErrorCode.SECURITY_UPDATE_REQUIRED;
            case BiometricPrompt.ERROR_VENDOR:
                return EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED;
            case BiometricPrompt.ERROR_NO_BIOMETRICS:
            case BiometricPrompt.ERROR_NO_DEVICE_CREDENTIAL:
            default:
                return EnrollmentErrorCode.ENROLLMENT_FAILED;
        }
    }

    private static int safeCanAuthenticate(BiometricManager manager, int authenticators) {
        try {
            return manager.canAuthenticate(authenticators);
        } catch (RuntimeException ignored) {
            return BiometricManager.BIOMETRIC_STATUS_UNKNOWN;
        }
    }
}
