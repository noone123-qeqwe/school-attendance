package com.school.attendance.biometrics.enrollment;

import android.content.Context;
import android.os.CancellationSignal;
import android.os.Handler;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.biometric.BiometricManager;
import androidx.biometric.BiometricPrompt;
import androidx.core.content.ContextCompat;
import androidx.fragment.app.FragmentActivity;

import java.security.Signature;

/**
 * Strict fingerprint-only per-operation cryptographic verifier for Android.
 *
 * <p>Uses modern {@link BiometricPrompt} + {@link BiometricManager.Authenticators#BIOMETRIC_STRONG}
 * with a hardware-backed Android Keystore {@link BiometricPrompt.CryptoObject} (or a verified
 * {@link VendorFingerprintProvider}), and NEVER uses deprecated {@code FingerprintManager} or
 * {@code DEVICE_CREDENTIAL} PIN/pattern/password fallback.
 *
 * <p>Crucially, before prompting, this verifier checks {@link FingerprintCapabilities}: if the
 * Android device has face or iris hardware alongside fingerprint without a verified vendor
 * fingerprint-only provider, it refuses to run and fails closed with
 * {@link EnrollmentErrorCode#FINGERPRINT_AUTHENTICATION_UNSUPPORTED}.
 */
public final class AndroidFingerprintVerifier {
    private AndroidFingerprintVerifier() {}

    public interface Callback {
        void onVerified(Signature signature);
        void onNotRecognized();
        void onError(EnrollmentErrorCode error);
    }

    public static void authenticate(
            @NonNull FragmentActivity activity,
            @NonNull Signature signature,
            @NonNull CancellationSignal cancellation,
            @NonNull Callback callback) {
        authenticate(activity, signature, cancellation, VendorFingerprintProvider.NONE, callback);
    }

    public static void authenticate(
            @NonNull FragmentActivity activity,
            @NonNull Signature signature,
            @NonNull CancellationSignal cancellation,
            @NonNull VendorFingerprintProvider vendorProvider,
            @NonNull Callback callback) {
        try {
            FingerprintCapabilities caps = FingerprintCapabilities.inspect(
                    new AndroidFingerprintCapabilities(activity, vendorProvider));

            if ("unavailable".equals(caps.hardware)) {
                callback.onError(EnrollmentErrorCode.FINGERPRINT_NO_HARDWARE);
                return;
            }
            if ("not-enrolled".equals(caps.enrollment)) {
                callback.onError(EnrollmentErrorCode.FINGERPRINT_NOT_ENROLLED);
                return;
            }
            if ("temporarily-unavailable".equals(caps.authentication)) {
                callback.onError(EnrollmentErrorCode.HARDWARE_UNAVAILABLE);
                return;
            }
            if (!caps.isStrictFingerprintOnlyAvailable()) {
                // Fail closed on multi-biometric Android devices where BIOMETRIC_STRONG
                // cannot guarantee fingerprint-only authentication.
                callback.onError(EnrollmentErrorCode.FINGERPRINT_AUTHENTICATION_UNSUPPORTED);
                return;
            }

            if (FingerprintCapabilities.EVIDENCE_VENDOR_FINGERPRINT.equals(caps.modalityEvidence)
                    && vendorProvider.isStrictFingerprintOnlySupported(activity)) {
                vendorProvider.authenticate(activity, signature, cancellation, callback);
                return;
            }

            // Dedicated fingerprint-only hardware verified via PackageManager + Keystore policy:
            // Use modern BiometricPrompt strictly bound to BIOMETRIC_STRONG (no DEVICE_CREDENTIAL).
            BiometricPrompt prompt = new BiometricPrompt(
                    activity,
                    ContextCompat.getMainExecutor(activity),
                    new BiometricPrompt.AuthenticationCallback() {
                        @Override
                        public void onAuthenticationSucceeded(@NonNull BiometricPrompt.AuthenticationResult result) {
                            if (cancellation.isCanceled()) {
                                callback.onError(EnrollmentErrorCode.ENROLLMENT_INTERRUPTED);
                                return;
                            }
                            BiometricPrompt.CryptoObject crypto = result.getCryptoObject();
                            if (crypto == null || crypto.getSignature() != signature) {
                                callback.onError(EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED);
                                return;
                            }
                            callback.onVerified(crypto.getSignature());
                        }

                        @Override
                        public void onAuthenticationFailed() {
                            callback.onNotRecognized();
                        }

                        @Override
                        public void onAuthenticationError(int errorCode, @NonNull CharSequence errString) {
                            callback.onError(AndroidPublicBiometricSubsystem.mapBiometricPromptError(errorCode));
                        }
                    });

            cancellation.setOnCancelListener(() -> {
                try {
                    prompt.cancelAuthentication();
                } catch (RuntimeException ignored) {
                }
            });

            BiometricPrompt.PromptInfo promptInfo = new BiometricPrompt.PromptInfo.Builder()
                    .setTitle("Fingerprint Verification")
                    .setSubtitle("Touch your fingerprint sensor to sign this security challenge.")
                    .setAllowedAuthenticators(BiometricManager.Authenticators.BIOMETRIC_STRONG)
                    .setNegativeButtonText("Use Password")
                    .build();

            prompt.authenticate(promptInfo, new BiometricPrompt.CryptoObject(signature));
        } catch (RuntimeException error) {
            callback.onError(EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED);
        }
    }

    /**
     * Source-compatible bridge overload for callers holding a Context. Requires a FragmentActivity
     * because modern AndroidX BiometricPrompt does not run on deprecated FingerprintManager.
     */
    public static void authenticate(
            @NonNull Context context,
            @NonNull Signature signature,
            @NonNull CancellationSignal cancellation,
            @Nullable Handler ignoredHandler,
            @NonNull Callback callback) {
        if (!(context instanceof FragmentActivity)) {
            callback.onError(EnrollmentErrorCode.FINGERPRINT_AUTHENTICATION_UNSUPPORTED);
            return;
        }
        authenticate((FragmentActivity) context, signature, cancellation, VendorFingerprintProvider.NONE, callback);
    }
}
