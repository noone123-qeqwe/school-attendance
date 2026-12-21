package com.school.attendance.biometrics.enrollment;

import android.content.Context;
import android.os.CancellationSignal;

import androidx.annotation.NonNull;
import androidx.fragment.app.FragmentActivity;

import java.security.Signature;

/**
 * Optional hook for verified OEM/vendor SDKs that guarantee fingerprint-only authentication
 * even on multi-biometric Android devices where AndroidX BiometricPrompt cannot isolate
 * fingerprint from face or iris sensors.
 *
 * <p>By default ({@link #NONE}), no vendor fingerprint-only provider is active and strict
 * fingerprint-only mode is permitted ONLY on devices with dedicated fingerprint-only hardware.
 */
public interface VendorFingerprintProvider {

    VendorFingerprintProvider NONE = new VendorFingerprintProvider() {
        @Override
        public boolean isStrictFingerprintOnlySupported(@NonNull Context context) {
            return false;
        }

        @Override
        @NonNull
        public String providerEvidence() {
            return "none";
        }

        @Override
        public void authenticate(
                @NonNull FragmentActivity activity,
                @NonNull Signature signature,
                @NonNull CancellationSignal cancellation,
                @NonNull AndroidFingerprintVerifier.Callback callback) {
            callback.onError(EnrollmentErrorCode.FINGERPRINT_AUTHENTICATION_UNSUPPORTED);
        }
    };

    boolean isStrictFingerprintOnlySupported(@NonNull Context context);

    @NonNull
    String providerEvidence();

    void authenticate(
            @NonNull FragmentActivity activity,
            @NonNull Signature signature,
            @NonNull CancellationSignal cancellation,
            @NonNull AndroidFingerprintVerifier.Callback callback);
}
