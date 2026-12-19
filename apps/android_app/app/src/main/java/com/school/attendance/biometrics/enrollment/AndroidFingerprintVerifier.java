package com.school.attendance.biometrics.enrollment;

import android.content.Context;
import android.content.pm.PackageManager;
import android.hardware.fingerprint.FingerprintManager;
import android.os.CancellationSignal;
import android.os.Handler;
import androidx.annotation.NonNull;

import java.security.Signature;

/** Runs an explicitly fingerprint-only, per-operation signing request. */
@SuppressWarnings("deprecation")
public final class AndroidFingerprintVerifier {
    private AndroidFingerprintVerifier() {}

    public interface Callback {
        void onVerified(Signature signature);
        void onNotRecognized();
        void onError(EnrollmentErrorCode error);
    }

    public static void authenticate(Context context, Signature signature, CancellationSignal cancellation,
                                    Handler handler, Callback callback) {
        try {
            FingerprintManager manager = context.getSystemService(FingerprintManager.class);
            if (manager == null) {
                callback.onError(EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED);
                return;
            }
            if (!manager.isHardwareDetected()) {
                callback.onError(context.getPackageManager().hasSystemFeature(PackageManager.FEATURE_FINGERPRINT)
                        ? EnrollmentErrorCode.HARDWARE_UNAVAILABLE : EnrollmentErrorCode.FINGERPRINT_NO_HARDWARE);
                return;
            }
            if (!manager.hasEnrolledFingerprints()) {
                callback.onError(EnrollmentErrorCode.FINGERPRINT_NOT_ENROLLED);
                return;
            }
            manager.authenticate(new FingerprintManager.CryptoObject(signature), cancellation, 0,
                    new FingerprintManager.AuthenticationCallback() {
                @Override public void onAuthenticationSucceeded(FingerprintManager.AuthenticationResult result) {
                    FingerprintManager.CryptoObject crypto = result.getCryptoObject();
                    if (crypto == null || crypto.getSignature() != signature) {
                        callback.onError(EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED);
                        return;
                    }
                    callback.onVerified(crypto.getSignature());
                }
                @Override public void onAuthenticationFailed() { callback.onNotRecognized(); }
                @Override public void onAuthenticationError(int code, @NonNull CharSequence message) {
                    callback.onError(AndroidPublicBiometricSubsystem.mapFingerprintError(code));
                }
            }, handler);
        } catch (RuntimeException error) {
            callback.onError(EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED);
        }
    }
}
