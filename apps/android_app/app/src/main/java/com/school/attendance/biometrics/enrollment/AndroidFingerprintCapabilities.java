package com.school.attendance.biometrics.enrollment;

import android.Manifest;
import android.content.Context;
import android.content.pm.PackageManager;
import android.hardware.fingerprint.FingerprintManager;
import android.os.Build;
import androidx.biometric.BiometricManager;
import org.json.JSONException;
import org.json.JSONObject;

/** Public Android APIs only. FingerprintManager identifies the modality; AndroidX does not. */
@SuppressWarnings("deprecation")
public final class AndroidFingerprintCapabilities implements FingerprintCapabilities.Probe {
    private final Context context;
    private final FingerprintManager manager;
    private final boolean managerError;
    public AndroidFingerprintCapabilities(Context context) {
        this.context = context.getApplicationContext();
        FingerprintManager found = null;
        boolean error = false;
        try { found = this.context.getSystemService(FingerprintManager.class); }
        catch (RuntimeException e) { error = true; }
        manager = found;
        managerError = error;
    }
    private FingerprintCapabilities.State state(boolean value) {
        return value ? FingerprintCapabilities.State.YES : FingerprintCapabilities.State.NO;
    }
    public FingerprintCapabilities.State feature() {
        PackageManager pm = context.getPackageManager();
        return pm == null ? FingerprintCapabilities.State.UNKNOWN :
                state(pm.hasSystemFeature(PackageManager.FEATURE_FINGERPRINT));
    }
    public FingerprintCapabilities.State sensor() {
        if (managerError) return FingerprintCapabilities.State.ERROR;
        return manager == null ? FingerprintCapabilities.State.UNKNOWN : state(manager.isHardwareDetected());
    }
    public FingerprintCapabilities.State enrolled() {
        if (managerError) return FingerprintCapabilities.State.ERROR;
        if (manager == null || !manager.isHardwareDetected()) return FingerprintCapabilities.State.UNKNOWN;
        return state(manager.hasEnrolledFingerprints());
    }
    public FingerprintCapabilities.State integration() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) return FingerprintCapabilities.State.NO;
        if (managerError) return FingerprintCapabilities.State.ERROR;
        if (context.checkSelfPermission(Manifest.permission.USE_FINGERPRINT) != PackageManager.PERMISSION_GRANTED)
            return FingerprintCapabilities.State.ERROR;
        return manager == null ? FingerprintCapabilities.State.UNKNOWN : FingerprintCapabilities.State.YES;
    }
    private FingerprintCapabilities.General general(int authenticators) {
        int result = BiometricManager.from(context).canAuthenticate(authenticators);
        if (result == BiometricManager.BIOMETRIC_SUCCESS) return FingerprintCapabilities.General.AVAILABLE;
        if (result == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED) return FingerprintCapabilities.General.NOT_ENROLLED;
        if (result == BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE) return FingerprintCapabilities.General.NO_HARDWARE;
        if (result == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE ||
                result == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED)
            return FingerprintCapabilities.General.TEMPORARY;
        return FingerprintCapabilities.General.UNKNOWN;
    }
    public FingerprintCapabilities.State keyPolicy() { return AndroidBiometricKeyPolicy.probe(); }
    public FingerprintCapabilities.General strong() { return general(BiometricManager.Authenticators.BIOMETRIC_STRONG); }
    public FingerprintCapabilities.General weak() { return general(BiometricManager.Authenticators.BIOMETRIC_WEAK); }

    public static JSONObject diagnostic(Context context) throws JSONException {
        FingerprintCapabilities c = FingerprintCapabilities.inspect(new AndroidFingerprintCapabilities(context));
        return new JSONObject().put("platform", "android-apk")
                .put("fingerprint", new JSONObject()
                        .put("hardware", new JSONObject().put("status", c.hardware).put("feature", c.hardwareEvidence).put("sensorAccess", c.sensorAccess))
                        .put("enrollment", new JSONObject().put("status", c.enrollment))
                        .put("authentication", new JSONObject().put("status", c.authentication).put("mode", c.mode)
                                .put("integration", c.integration).put("strength", c.strength)
                                .put("keyPolicy", c.keyPolicy).put("prompt", "not-tested"))
                        .put("generalBiometric", new JSONObject().put("strong", c.generalStrong).put("weak", c.generalWeak))
                        .put("sensorTechnology", "unknown").put("sensorLocation", "unknown"));
    }
}
