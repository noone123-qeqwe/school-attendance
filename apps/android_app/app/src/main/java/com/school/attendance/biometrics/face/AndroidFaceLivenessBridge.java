package com.school.attendance.biometrics.face;

import android.Manifest;
import android.content.Context;
import android.content.pm.PackageManager;
import android.hardware.camera2.CameraCharacteristics;
import android.hardware.camera2.CameraManager;
import android.os.Build;
import android.webkit.JavascriptInterface;

import androidx.annotation.NonNull;
import androidx.core.content.ContextCompat;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.util.function.BooleanSupplier;

/**
 * Origin-checked native Android WebView bridge for professional Face Liveness SDKs
 * (FaceTec Android SDK AAR & AWS Amplify Android Rekognition Face Liveness) and
 * Camera2 front-facing hardware capability inspection.
 *
 * Security rules:
 * - Only operates when the WebView is strictly on the verified attendance HTTPS origin.
 * - Never embeds FaceTec server keys or AWS credentials in the APK.
 * - Never substitutes a static JPEG capture when an official liveness SDK is requested.
 */
public final class AndroidFaceLivenessBridge {

    private static final String FACETEC_SDK_CLASS = "com.facetec.sdk.FaceTecSDK";
    private static final String AWS_LIVENESS_CLASS = "com.amplifyframework.ui.liveness.ui.FaceLivenessDetector";

    private final Context appContext;
    private final BooleanSupplier originGuard;

    public AndroidFaceLivenessBridge(@NonNull Context context, @NonNull BooleanSupplier originGuard) {
        this.appContext = context.getApplicationContext();
        this.originGuard = originGuard;
    }

    public FaceLivenessCapabilities inspectCapabilities() {
        boolean hasFront = hasFrontFacingCamera(appContext);
        boolean camGranted = ContextCompat.checkSelfPermission(appContext, Manifest.permission.CAMERA)
                == PackageManager.PERMISSION_GRANTED;
        boolean hasFaceTec = isClassAvailable(FACETEC_SDK_CLASS);
        boolean hasAws = isClassAvailable(AWS_LIVENESS_CLASS);
        return new FaceLivenessCapabilities(Build.VERSION.SDK_INT, hasFront, camGranted, hasFaceTec, hasAws);
    }

    @JavascriptInterface
    public String getFaceLivenessCapabilities() {
        JSONObject out = new JSONObject();
        try {
            if (!originGuard.getAsBoolean()) {
                out.put("allowed", false);
                out.put("supported_providers", new JSONArray());
                return out.toString();
            }
            FaceLivenessCapabilities caps = inspectCapabilities();
            JSONArray providers = new JSONArray();
            for (String p : caps.supportedNativeProviders()) {
                providers.put(p);
            }
            out.put("allowed", true);
            out.put("platform", "android");
            out.put("api_level", caps.getApiLevel());
            out.put("has_front_camera", caps.hasFrontCamera());
            out.put("camera_permission_granted", caps.isCameraPermissionGranted());
            out.put("supported_providers", providers);
            out.put("facetec_native_sdk", caps.isFaceTecSdkPresent());
            out.put("aws_amplify_liveness_sdk", caps.isAwsAmplifyLivenessPresent());
        } catch (JSONException ignored) {
        }
        return out.toString();
    }

    @JavascriptInterface
    public String startFaceLivenessSession(String sessionJson) {
        JSONObject res = new JSONObject();
        try {
            if (!originGuard.getAsBoolean()) {
                return errorJson("LIVENESS_SESSION_MISMATCH", "Native face liveness is restricted to the official attendance origin.");
            }
            JSONObject req = new JSONObject(sessionJson == null ? "{}" : sessionJson);
            String provider = req.optString("provider", "");
            FaceLivenessCapabilities caps = inspectCapabilities();
            String blocking = caps.blockingErrorCode(provider);
            if (blocking != null) {
                String message = "CAMERA_PERMISSION_DENIED".equals(blocking)
                        ? "Camera permission is required for live face verification. Enable camera permission in Android Settings."
                        : ("CAMERA_NOT_AVAILABLE".equals(blocking)
                            ? "No front-facing camera was found on this Android device."
                            : "The official native " + provider + " SDK module is not bundled in this APK build.");
                return errorJson(blocking, message);
            }

            // When the licensed FaceTec AAR or AWS Amplify Liveness module is linked into build.gradle,
            // dispatch into the native Activity launcher here and return its genuine FaceScan / session result.
            res.put("error_code", "LIVENESS_SESSION_CREATION_FAILED");
            res.put("message", "Native SDK launcher requires licensed " + provider + " Android AAR/dependency.");
        } catch (JSONException e) {
            return errorJson("INCOMPLETE_CAPTURE", "Invalid liveness session configuration.");
        }
        return res.toString();
    }

    @JavascriptInterface
    public void cancelFaceLivenessSession() {
        // Idempotent native session cancel hook.
    }

    private static boolean hasFrontFacingCamera(Context context) {
        try {
            CameraManager manager = (CameraManager) context.getSystemService(Context.CAMERA_SERVICE);
            if (manager == null) {
                return context.getPackageManager().hasSystemFeature(PackageManager.FEATURE_CAMERA_FRONT);
            }
            for (String cameraId : manager.getCameraIdList()) {
                CameraCharacteristics chars = manager.getCameraCharacteristics(cameraId);
                Integer facing = chars.get(CameraCharacteristics.LENS_FACING);
                if (facing != null && facing == CameraCharacteristics.LENS_FACING_FRONT) {
                    return true;
                }
            }
        } catch (Exception ignored) {
            return context.getPackageManager().hasSystemFeature(PackageManager.FEATURE_CAMERA_FRONT);
        }
        return false;
    }

    private static boolean isClassAvailable(String fqcn) {
        try {
            Class.forName(fqcn, false, AndroidFaceLivenessBridge.class.getClassLoader());
            return true;
        } catch (Throwable ignored) {
            return false;
        }
    }

    private static String errorJson(String code, String message) {
        JSONObject obj = new JSONObject();
        try {
            obj.put("error_code", code);
            obj.put("message", message);
        } catch (JSONException ignored) {
        }
        return obj.toString();
    }
}
