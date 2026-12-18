package com.school.attendance.biometrics.enrollment;

import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.hardware.fingerprint.FingerprintManager;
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
 * {@link FingerprintManager}, {@link BiometricManager}, {@link BiometricPrompt} error constants, and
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
            "Android handles biometric acquisition, sensor-specific processing, template generation, "
                    + "and enrollment inside its trusted biometric subsystem. Public app APIs do not "
                    + "disclose whether a fingerprint sensor is capacitive, optical, or ultrasonic and "
                    + "do not expose scans or templates. General device verification uses Android's "
                    + "biometric prompt; an explicit fingerprint-only request uses the public "
                    + "FingerprintManager API and the same per-operation Keystore key.";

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

        FingerprintReadiness fingerprint = inspectFingerprintReadiness(appContext, featurePresent);
        return describeCapabilities(featurePresent, fingerprint.hardwareKnown, fingerprint.hardwarePresent,
                fingerprint.enrollmentKnown, fingerprint.hasEnrolledFingerprints,
                fingerprint.nativeAuthenticationSupported, strong, weak);
    }

    static SensorCapabilityProfile describeCapabilities(boolean featurePresent, int strong, int weak) {
        return describeCapabilities(featurePresent, false, featurePresent, false, false, false, strong, weak);
    }

    static SensorCapabilityProfile describeCapabilities(boolean featurePresent,
                                                         boolean fingerprintHardwareKnown,
                                                         boolean fingerprintHardwarePresent,
                                                         boolean fingerprintEnrollmentKnown,
                                                         boolean hasEnrolledFingerprints,
                                                         boolean nativeAuthenticationSupported,
                                                         int strong, int weak) {
        boolean hardwarePresent = featurePresent || reportsBiometricHardware(strong) || reportsBiometricHardware(weak);
        boolean hasEnrolled = strong == BiometricManager.BIOMETRIC_SUCCESS
                || weak == BiometricManager.BIOMETRIC_SUCCESS;
        SensorCapabilityProfile.BiometricStrength strength = SensorCapabilityProfile.BiometricStrength.UNKNOWN;
        EnrollmentErrorCode availabilityError = null;

        // Only a strong biometric can authorize the app's per-operation Keystore key.
        if (strong == BiometricManager.BIOMETRIC_SUCCESS) {
            strength = SensorCapabilityProfile.BiometricStrength.STRONG_CLASS_3;
        } else if (strong == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED) {
            availabilityError = EnrollmentErrorCode.SECURITY_UPDATE_REQUIRED;
        } else if (strong == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE) {
            availabilityError = EnrollmentErrorCode.HARDWARE_UNAVAILABLE;
        } else if (strong == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED) {
            availabilityError = EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED;
        } else if (strong == BiometricManager.BIOMETRIC_STATUS_UNKNOWN) {
            // Older SDKs may be inconclusive. Only try the strong CryptoObject flow with
            // a confirmed enrollment, and let Keystore enforce authorization on each use.
            if (!hasEnrolled) availabilityError = weak == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED
                    ? EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED : EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED;
        } else if (!hardwarePresent && strong == BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE) {
            strength = SensorCapabilityProfile.BiometricStrength.NONE;
            availabilityError = EnrollmentErrorCode.NO_HARDWARE;
        } else {
            availabilityError = EnrollmentErrorCode.STRONG_BIOMETRIC_REQUIRED;
        }
        if (weak == BiometricManager.BIOMETRIC_SUCCESS && availabilityError != null) {
            strength = SensorCapabilityProfile.BiometricStrength.WEAK_CLASS_2;
        }

        return SensorCapabilityProfile.builder(FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED)
                .nativeAcquisitionMethod(null)
                .sensorId(null)
                .hardwarePresent(hardwarePresent)
                .fingerprintFeatureReported(featurePresent)
                .fingerprintHardwareKnown(fingerprintHardwareKnown || featurePresent)
                .fingerprintHardwarePresent(fingerprintHardwarePresent || featurePresent)
                .fingerprintEnrollmentKnown(fingerprintEnrollmentKnown)
                .hasEnrolledFingerprints(hasEnrolledFingerprints)
                .supportsFingerprintOnlyAuthentication(nativeAuthenticationSupported)
                .hasEnrolledBiometrics(hasEnrolled)
                .biometricStrength(strength)
                .disclosedByPlatform(false)
                .exposesRawAcquisition(false)
                .exposesQualityFeedback(false)
                .exposesMultiSampleEnrollment(false)
                .availabilityError(availabilityError)
                .vendorName(Build.MANUFACTURER)
                .modelName(Build.MODEL)
                .disclosureNote(hardwarePresent
                        ? ANDROID_SANDBOX_NOTE
                        : "Android does not report an available biometric sensor on this device.")
                .build();
    }

    @SuppressWarnings("deprecation")
    private static FingerprintReadiness inspectFingerprintReadiness(Context context, boolean featureReported) {
        FingerprintManager manager = null;
        try {
            manager = context.getSystemService(FingerprintManager.class);
        } catch (RuntimeException ignored) {
            // Keep the fingerprint state unknown if the platform service cannot be queried.
        }

        if (manager == null) {
            return new FingerprintReadiness(featureReported, featureReported, false, false, false);
        }

        try {
            boolean detected = manager.isHardwareDetected();
            boolean hardwarePresent = detected || featureReported;
            boolean enrollmentKnown = detected || !featureReported;
            boolean enrolled = detected && manager.hasEnrolledFingerprints();
            return new FingerprintReadiness(true, hardwarePresent, enrollmentKnown, enrolled, detected);
        } catch (RuntimeException ignored) {
            return new FingerprintReadiness(featureReported, featureReported, false, false, false);
        }
    }

    private static final class FingerprintReadiness {
        final boolean hardwareKnown;
        final boolean hardwarePresent;
        final boolean enrollmentKnown;
        final boolean hasEnrolledFingerprints;
        final boolean nativeAuthenticationSupported;

        FingerprintReadiness(boolean hardwareKnown, boolean hardwarePresent, boolean enrollmentKnown,
                             boolean hasEnrolledFingerprints, boolean nativeAuthenticationSupported) {
            this.hardwareKnown = hardwareKnown;
            this.hardwarePresent = hardwarePresent;
            this.enrollmentKnown = enrollmentKnown;
            this.hasEnrolledFingerprints = hasEnrolledFingerprints;
            this.nativeAuthenticationSupported = nativeAuthenticationSupported;
        }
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

    @Nullable
    public static Intent createSystemEnrollmentIntent(@NonNull SensorCapabilityProfile profile) {
        if (profile.getAvailabilityError() != EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED) return null;
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return new Intent(Settings.ACTION_SECURITY_SETTINGS);
        return new Intent(Settings.ACTION_BIOMETRIC_ENROLL)
                .putExtra(Settings.EXTRA_BIOMETRIC_AUTHENTICATORS_ALLOWED,
                        android.hardware.biometrics.BiometricManager.Authenticators.BIOMETRIC_STRONG);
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
            case BiometricPrompt.ERROR_NO_BIOMETRICS:
                return EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED;
            case BiometricPrompt.ERROR_VENDOR:
                return EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED;
            case BiometricPrompt.ERROR_NO_DEVICE_CREDENTIAL:
            default:
                return EnrollmentErrorCode.ENROLLMENT_FAILED;
        }
    }

    /** Maps fingerprint-only Android service errors without treating them as generic biometrics. */
    @NonNull
    @SuppressWarnings("deprecation")
    public static EnrollmentErrorCode mapFingerprintError(int errorCode) {
        switch (errorCode) {
            case FingerprintManager.FINGERPRINT_ERROR_HW_NOT_PRESENT:
                return EnrollmentErrorCode.FINGERPRINT_NO_HARDWARE;
            case FingerprintManager.FINGERPRINT_ERROR_HW_UNAVAILABLE:
                return EnrollmentErrorCode.HARDWARE_UNAVAILABLE;
            case FingerprintManager.FINGERPRINT_ERROR_NO_FINGERPRINTS:
                return EnrollmentErrorCode.FINGERPRINT_NOT_ENROLLED;
            case FingerprintManager.FINGERPRINT_ERROR_LOCKOUT:
                return EnrollmentErrorCode.LOCKOUT;
            case FingerprintManager.FINGERPRINT_ERROR_LOCKOUT_PERMANENT:
                return EnrollmentErrorCode.LOCKOUT_PERMANENT;
            case FingerprintManager.FINGERPRINT_ERROR_TIMEOUT:
                return EnrollmentErrorCode.TIMEOUT;
            case FingerprintManager.FINGERPRINT_ERROR_CANCELED:
            case FingerprintManager.FINGERPRINT_ERROR_USER_CANCELED:
                return EnrollmentErrorCode.ENROLLMENT_INTERRUPTED;
            case FingerprintManager.FINGERPRINT_ERROR_UNABLE_TO_PROCESS:
                return EnrollmentErrorCode.POOR_QUALITY;
            default:
                return EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED;
        }
    }

    private static int safeCanAuthenticate(BiometricManager manager, int authenticators) {
        try {
            return manager.canAuthenticate(authenticators);
        } catch (RuntimeException ignored) {
            return BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE;
        }
    }

    private static boolean reportsBiometricHardware(int status) {
        return status == BiometricManager.BIOMETRIC_SUCCESS
                || status == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED
                || status == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE
                || status == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED;
    }
}
