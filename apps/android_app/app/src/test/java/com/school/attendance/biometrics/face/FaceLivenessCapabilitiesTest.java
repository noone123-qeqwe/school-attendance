package com.school.attendance.biometrics.face;

import java.util.List;

/** Standalone JVM verification for Android face liveness capability rules. */
public final class FaceLivenessCapabilitiesTest {
    public static void main(String[] args) {
        testNoFrontCameraReturnsCameraNotAvailable();
        testMissingPermissionReturnsCameraPermissionDenied();
        testUnbundledSdkFailsClosedWithoutSilentDowngrade();
        testBundledFaceTecAndAwsReportSupported();
        System.out.println("PASS: FaceLivenessCapabilitiesTest (4 assertions)");
    }

    private static void testNoFrontCameraReturnsCameraNotAvailable() {
        FaceLivenessCapabilities caps = new FaceLivenessCapabilities(34, false, true, true, true);
        assertEquals("CAMERA_NOT_AVAILABLE", caps.blockingErrorCode("facetec"), "no front camera");
        assertTrue(caps.supportedNativeProviders().isEmpty(), "supported providers empty without front camera");
    }

    private static void testMissingPermissionReturnsCameraPermissionDenied() {
        FaceLivenessCapabilities caps = new FaceLivenessCapabilities(34, true, false, true, false);
        assertEquals("CAMERA_PERMISSION_DENIED", caps.blockingErrorCode("facetec"), "missing camera permission");
    }

    private static void testUnbundledSdkFailsClosedWithoutSilentDowngrade() {
        FaceLivenessCapabilities caps = new FaceLivenessCapabilities(34, true, true, false, false);
        assertEquals("LIVENESS_SESSION_CREATION_FAILED", caps.blockingErrorCode("facetec"), "missing facetec AAR");
        assertEquals("LIVENESS_SESSION_CREATION_FAILED", caps.blockingErrorCode("aws_rekognition"), "missing aws sdk");
        assertTrue(caps.supportedNativeProviders().isEmpty(), "no native providers when neither SDK linked");
    }

    private static void testBundledFaceTecAndAwsReportSupported() {
        FaceLivenessCapabilities caps = new FaceLivenessCapabilities(34, true, true, true, true);
        assertEquals(null, caps.blockingErrorCode("facetec"), "facetec ready");
        assertEquals(null, caps.blockingErrorCode("aws_rekognition"), "aws ready");
        List<String> list = caps.supportedNativeProviders();
        assertTrue(list.contains("facetec") && list.contains("aws_rekognition"), "both providers advertised when linked");
    }

    private static void assertEquals(Object expected, Object actual, String label) {
        if (expected == null ? actual != null : !expected.equals(actual)) {
            throw new AssertionError(label + ": expected=" + expected + " actual=" + actual);
        }
    }

    private static void assertTrue(boolean cond, String label) {
        if (!cond) {
            throw new AssertionError("Assertion failed: " + label);
        }
    }
}
