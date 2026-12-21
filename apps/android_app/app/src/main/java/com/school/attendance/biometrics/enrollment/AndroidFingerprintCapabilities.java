package com.school.attendance.biometrics.enrollment;

import android.content.Context;
import android.content.pm.PackageManager;
import android.os.Build;

import androidx.annotation.NonNull;
import androidx.biometric.BiometricManager;

import org.json.JSONException;
import org.json.JSONObject;

/**
 * Modern Android capability probe using PackageManager hardware features, AndroidX
 * BiometricManager (BIOMETRIC_STRONG / BIOMETRIC_WEAK), Android Keystore key policy,
 * and optional verified vendor fingerprint-only providers.
 *
 * <p>Does NOT use deprecated {@code android.hardware.fingerprint.FingerprintManager}.
 */
public final class AndroidFingerprintCapabilities implements FingerprintCapabilities.Probe {
    // PackageManager.FEATURE_FACE and FEATURE_IRIS constants (API 29+), queried safely by string on API 24+.
    public static final String SYSTEM_FEATURE_FACE = "android.hardware.biometrics.face";
    public static final String SYSTEM_FEATURE_IRIS = "android.hardware.biometrics.iris";

    private final Context context;
    private final VendorFingerprintProvider vendorProvider;

    public AndroidFingerprintCapabilities(@NonNull Context context) {
        this(context, VendorFingerprintProvider.NONE);
    }

    public AndroidFingerprintCapabilities(@NonNull Context context, @NonNull VendorFingerprintProvider vendorProvider) {
        this.context = context.getApplicationContext();
        this.vendorProvider = vendorProvider != null ? vendorProvider : VendorFingerprintProvider.NONE;
    }

    private FingerprintCapabilities.State state(boolean value) {
        return value ? FingerprintCapabilities.State.YES : FingerprintCapabilities.State.NO;
    }

    @Override
    public FingerprintCapabilities.State feature() {
        PackageManager pm = context.getPackageManager();
        return pm == null ? FingerprintCapabilities.State.UNKNOWN
                : state(pm.hasSystemFeature(PackageManager.FEATURE_FINGERPRINT));
    }

    @Override
    public FingerprintCapabilities.State faceFeature() {
        PackageManager pm = context.getPackageManager();
        return pm == null ? FingerprintCapabilities.State.UNKNOWN
                : state(pm.hasSystemFeature(SYSTEM_FEATURE_FACE));
    }

    @Override
    public FingerprintCapabilities.State irisFeature() {
        PackageManager pm = context.getPackageManager();
        return pm == null ? FingerprintCapabilities.State.UNKNOWN
                : state(pm.hasSystemFeature(SYSTEM_FEATURE_IRIS));
    }

    @Override
    public FingerprintCapabilities.State vendorFingerprintOnly() {
        try {
            return state(vendorProvider.isStrictFingerprintOnlySupported(context));
        } catch (RuntimeException e) {
            return FingerprintCapabilities.State.ERROR;
        }
    }

    @Override
    public FingerprintCapabilities.State sensor() {
        FingerprintCapabilities.State fpFeature = feature();
        if (fpFeature != FingerprintCapabilities.State.YES) {
            return fpFeature;
        }
        FingerprintCapabilities.General strongStatus = strong();
        if (strongStatus == FingerprintCapabilities.General.NO_HARDWARE) {
            return FingerprintCapabilities.State.NO;
        }
        if (strongStatus == FingerprintCapabilities.General.TEMPORARY) {
            return FingerprintCapabilities.State.NO;
        }
        if (strongStatus == FingerprintCapabilities.General.ERROR) {
            return FingerprintCapabilities.State.ERROR;
        }
        return FingerprintCapabilities.State.YES;
    }

    @Override
    public FingerprintCapabilities.State enrolled() {
        if (feature() != FingerprintCapabilities.State.YES) {
            return FingerprintCapabilities.State.UNKNOWN;
        }
        FingerprintCapabilities.General strongStatus = strong();
        if (strongStatus == FingerprintCapabilities.General.AVAILABLE) {
            return FingerprintCapabilities.State.YES;
        }
        if (strongStatus == FingerprintCapabilities.General.NOT_ENROLLED) {
            return FingerprintCapabilities.State.NO;
        }
        if (strongStatus == FingerprintCapabilities.General.ERROR) {
            return FingerprintCapabilities.State.ERROR;
        }
        return FingerprintCapabilities.State.UNKNOWN;
    }

    @Override
    public FingerprintCapabilities.State integration() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) {
            return FingerprintCapabilities.State.NO;
        }
        try {
            BiometricManager.from(context);
            return FingerprintCapabilities.State.YES;
        } catch (RuntimeException e) {
            return FingerprintCapabilities.State.ERROR;
        }
    }

    private FingerprintCapabilities.General general(int authenticators) {
        try {
            int result = BiometricManager.from(context).canAuthenticate(authenticators);
            if (result == BiometricManager.BIOMETRIC_SUCCESS) return FingerprintCapabilities.General.AVAILABLE;
            if (result == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED) return FingerprintCapabilities.General.NOT_ENROLLED;
            if (result == BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE) return FingerprintCapabilities.General.NO_HARDWARE;
            if (result == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE
                    || result == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED) {
                return FingerprintCapabilities.General.TEMPORARY;
            }
            return FingerprintCapabilities.General.UNKNOWN;
        } catch (RuntimeException e) {
            return FingerprintCapabilities.General.ERROR;
        }
    }

    @Override
    public FingerprintCapabilities.State keyPolicy() {
        return AndroidBiometricKeyPolicy.probe();
    }

    @Override
    public FingerprintCapabilities.General strong() {
        return general(BiometricManager.Authenticators.BIOMETRIC_STRONG);
    }

    @Override
    public FingerprintCapabilities.General weak() {
        return general(BiometricManager.Authenticators.BIOMETRIC_WEAK);
    }

    public static JSONObject diagnostic(Context context) throws JSONException {
        return diagnostic(context, VendorFingerprintProvider.NONE);
    }

    public static JSONObject diagnostic(Context context, VendorFingerprintProvider vendorProvider) throws JSONException {
        FingerprintCapabilities c = FingerprintCapabilities.inspect(
                new AndroidFingerprintCapabilities(context, vendorProvider));
        return new JSONObject().put("platform", "android-apk")
                .put("fingerprint", new JSONObject()
                        .put("hardware", new JSONObject()
                                .put("status", c.hardware)
                                .put("feature", c.hardwareEvidence)
                                .put("sensorAccess", c.sensorAccess)
                                .put("faceFeature", c.faceFeature)
                                .put("irisFeature", c.irisFeature)
                                .put("multiBiometricHardware", c.multiBiometricHardware))
                        .put("enrollment", new JSONObject().put("status", c.enrollment))
                        .put("authentication", new JSONObject()
                                .put("status", c.authentication)
                                .put("mode", c.mode)
                                .put("modalityEvidence", c.modalityEvidence)
                                .put("integration", c.integration)
                                .put("strength", c.strength)
                                .put("keyPolicy", c.keyPolicy)
                                .put("deprecatedApiUsed", false)
                                .put("deviceCredentialFallback", false)
                                .put("prompt", "not-tested"))
                        .put("generalBiometric", new JSONObject().put("strong", c.generalStrong).put("weak", c.generalWeak))
                        .put("sensorTechnology", "unknown")
                        .put("sensorLocation", "unknown"));
    }
}
