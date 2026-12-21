package com.school.attendance.biometrics.face;

import java.util.ArrayList;
import java.util.Collections;
import java.util.List;

/**
 * Pure-JVM hardware & SDK capability evaluator for native Android face liveness
 * (FaceTec Android SDK and Amazon Rekognition Amplify Android Liveness).
 * Reports honest availability without ever silently substituting static photos.
 */
public final class FaceLivenessCapabilities {

    public static final String PROVIDER_FACETEC = "facetec";
    public static final String PROVIDER_AWS_REKOGNITION = "aws_rekognition";

    private final int apiLevel;
    private final boolean hasFrontCamera;
    private final boolean cameraPermissionGranted;
    private final boolean faceTecSdkPresent;
    private final boolean awsAmplifyLivenessPresent;

    public FaceLivenessCapabilities(
            int apiLevel,
            boolean hasFrontCamera,
            boolean cameraPermissionGranted,
            boolean faceTecSdkPresent,
            boolean awsAmplifyLivenessPresent
    ) {
        this.apiLevel = apiLevel;
        this.hasFrontCamera = hasFrontCamera;
        this.cameraPermissionGranted = cameraPermissionGranted;
        this.faceTecSdkPresent = faceTecSdkPresent;
        this.awsAmplifyLivenessPresent = awsAmplifyLivenessPresent;
    }

    public int getApiLevel() {
        return apiLevel;
    }

    public boolean hasFrontCamera() {
        return hasFrontCamera;
    }

    public boolean isCameraPermissionGranted() {
        return cameraPermissionGranted;
    }

    public boolean isFaceTecSdkPresent() {
        return faceTecSdkPresent;
    }

    public boolean isAwsAmplifyLivenessPresent() {
        return awsAmplifyLivenessPresent;
    }

    /** Returns official native liveness providers available on this Android build & device. */
    public List<String> supportedNativeProviders() {
        if (!hasFrontCamera || apiLevel < 24) {
            return Collections.emptyList();
        }
        List<String> providers = new ArrayList<>();
        if (faceTecSdkPresent) {
            providers.add(PROVIDER_FACETEC);
        }
        if (awsAmplifyLivenessPresent) {
            providers.add(PROVIDER_AWS_REKOGNITION);
        }
        return Collections.unmodifiableList(providers);
    }

    /** Validates whether a requested provider session can launch natively on this device. */
    public String blockingErrorCode(String requestedProvider) {
        if (!hasFrontCamera) {
            return "CAMERA_NOT_AVAILABLE";
        }
        if (!cameraPermissionGranted) {
            return "CAMERA_PERMISSION_DENIED";
        }
        if (PROVIDER_FACETEC.equals(requestedProvider) && !faceTecSdkPresent) {
            return "LIVENESS_SESSION_CREATION_FAILED";
        }
        if (PROVIDER_AWS_REKOGNITION.equals(requestedProvider) && !awsAmplifyLivenessPresent) {
            return "LIVENESS_SESSION_CREATION_FAILED";
        }
        if (!PROVIDER_FACETEC.equals(requestedProvider) && !PROVIDER_AWS_REKOGNITION.equals(requestedProvider)) {
            return "LIVENESS_SESSION_CREATION_FAILED";
        }
        return null;
    }
}
