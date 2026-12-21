import XCTest
@testable import SmartAttendanceBiometrics

final class IOSFaceLivenessTests: XCTestCase {
    func testNoFrontCameraReturnsCameraNotAvailable() {
        let caps = IOSFaceLivenessCapabilities(
            hasFrontCamera: false,
            cameraAuthorized: true,
            faceTecSDKAvailable: true,
            awsAmplifyLivenessAvailable: true
        )
        XCTAssertEqual(caps.blockingErrorCode(for: "facetec"), "CAMERA_NOT_AVAILABLE")
        XCTAssertTrue(caps.supportedProviders.isEmpty)
    }

    func testDeniedCameraPermissionBlocksLiveness() {
        let caps = IOSFaceLivenessCapabilities(
            hasFrontCamera: true,
            cameraAuthorized: false,
            faceTecSDKAvailable: true,
            awsAmplifyLivenessAvailable: false
        )
        XCTAssertEqual(caps.blockingErrorCode(for: "facetec"), "CAMERA_PERMISSION_DENIED")
    }

    func testUnlinkedNativeSDKFailsClosedWithoutSilentDowngrade() {
        let caps = IOSFaceLivenessCapabilities(
            hasFrontCamera: true,
            cameraAuthorized: true,
            faceTecSDKAvailable: false,
            awsAmplifyLivenessAvailable: false
        )
        XCTAssertEqual(caps.blockingErrorCode(for: "facetec"), "LIVENESS_SESSION_CREATION_FAILED")
        XCTAssertEqual(caps.blockingErrorCode(for: "aws_rekognition"), "LIVENESS_SESSION_CREATION_FAILED")
    }

    func testLinkedFaceTecAndAwsReportSupported() {
        let caps = IOSFaceLivenessCapabilities(
            hasFrontCamera: true,
            cameraAuthorized: true,
            faceTecSDKAvailable: true,
            awsAmplifyLivenessAvailable: true
        )
        XCTAssertNil(caps.blockingErrorCode(for: "facetec"))
        XCTAssertNil(caps.blockingErrorCode(for: "aws_rekognition"))
        XCTAssertEqual(caps.supportedProviders, ["facetec", "aws_rekognition"])
    }
}
