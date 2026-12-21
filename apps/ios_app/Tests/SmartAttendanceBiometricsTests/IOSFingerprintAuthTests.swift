import XCTest
@testable import SmartAttendanceBiometrics

final class MockBiometryProvider: BiometryContextProviding {
    var canEvaluate: Bool
    var biometryType: IOSBiometryHardwareType
    var errorCode: Int?
    var evalError: IOSBiometricError?

    init(
        canEvaluate: Bool,
        biometryType: IOSBiometryHardwareType,
        errorCode: Int? = nil,
        evalError: IOSBiometricError? = nil
    ) {
        self.canEvaluate = canEvaluate
        self.biometryType = biometryType
        self.errorCode = errorCode
        self.evalError = evalError
    }

    func canEvaluateBiometricsOnly() -> (canEvaluate: Bool, biometryType: IOSBiometryHardwareType, errorCode: Int?) {
        return (canEvaluate, biometryType, errorCode)
    }

    func evaluateBiometricsOnly(localizedReason: String) async throws {
        if let evalError = evalError {
            throw evalError
        }
        if biometryType != .touchID {
            throw biometryType == .faceID
                ? IOSBiometricError.faceIDNotAllowedForFingerprintOnly
                : IOSBiometricError.fingerprintUnavailable(reason: "No Touch ID")
        }
        if !canEvaluate {
            throw IOSBiometricError.authenticationFailed
        }
    }
}

final class IOSFingerprintAuthTests: XCTestCase {
    func testTouchIDDeviceEnablesStrictFingerprintOnly() throws {
        let caps = IOSBiometricCapabilities(
            provider: MockBiometryProvider(canEvaluate: true, biometryType: .touchID)
        )
        let report = caps.inspect()
        XCTAssertTrue(report.strictFingerprintOnlyAvailable)
        XCTAssertEqual(report.authModality, .fingerprintOnly)
        XCTAssertEqual(report.modalityEvidence, "ios_touch_id_secure_enclave")
        XCTAssertFalse(report.passcodeFallbackEnabled)

        let client = NativeBiometricAuthClient(
            baseURL: URL(string: "https://attendance.example.test")!,
            capabilities: caps
        )
        let body = try client.buildLoginVerificationBody(
            identifier: "2026-0001",
            deviceId: "ios-touchid-01",
            credentialId: UUID().uuidString,
            challenge: String(repeating: "a", count: 64),
            signatureBase64: "MEUCIQ=="
        )
        XCTAssertEqual(body["require_fingerprint_only"] as? Bool, true)
    }

    func testFaceIDDeviceDisablesFingerprintOnlyAndRefusesSubstitution() {
        let caps = IOSBiometricCapabilities(
            provider: MockBiometryProvider(canEvaluate: true, biometryType: .faceID)
        )
        let report = caps.inspect()
        XCTAssertFalse(report.strictFingerprintOnlyAvailable)
        XCTAssertEqual(report.authModality, .deviceBiometric)
        XCTAssertEqual(report.modalityEvidence, "ios_face_id")
        XCTAssertFalse(report.passcodeFallbackEnabled)

        let client = NativeBiometricAuthClient(
            baseURL: URL(string: "https://attendance.example.test")!,
            capabilities: caps
        )
        XCTAssertThrowsError(try client.assertTouchIDStrictEligible()) { error in
            XCTAssertEqual(error as? IOSBiometricError, .faceIDNotAllowedForFingerprintOnly)
        }
    }

    func testDeviceWithoutBiometryDisablesFingerprintOnly() {
        let caps = IOSBiometricCapabilities(
            provider: MockBiometryProvider(canEvaluate: false, biometryType: .none)
        )
        let report = caps.inspect()
        XCTAssertFalse(report.strictFingerprintOnlyAvailable)
        XCTAssertEqual(report.authModality, .unavailable)
    }

    func testTouchIDNotEnrolledDisablesFingerprintOnly() {
        let caps = IOSBiometricCapabilities(
            provider: MockBiometryProvider(
                canEvaluate: false,
                biometryType: .touchID,
                errorCode: IOSBiometricCapabilities.laErrorBiometryNotEnrolled
            )
        )
        let report = caps.inspect()
        XCTAssertFalse(report.strictFingerprintOnlyAvailable)
        XCTAssertEqual(report.enrollmentStatus, "not-enrolled")
    }

    func testTouchIDLockoutIsReportedTemporarilyUnavailable() {
        let caps = IOSBiometricCapabilities(
            provider: MockBiometryProvider(
                canEvaluate: false,
                biometryType: .touchID,
                errorCode: IOSBiometricCapabilities.laErrorBiometryLockout
            )
        )
        let report = caps.inspect()
        XCTAssertFalse(report.strictFingerprintOnlyAvailable)
        XCTAssertEqual(report.availabilityStatus, "temporarily-unavailable")
    }

    func testCanonicalPayloadAndSpkiPemExport() throws {
        let payload = SecureEnclaveKeyManager.canonicalPayload(
            purpose: "login",
            userId: 42,
            deviceId: "ios-01",
            challenge: String(repeating: "f", count: 64)
        )
        XCTAssertEqual(
            payload,
            "smart-attendance-native-bio:v1|login|42|ios-01|\(String(repeating: "f", count: 64))"
        )

        var rawKey = Data([0x04])
        rawKey.append(Data(repeating: 0x11, count: 64))
        let pem = try SecureEnclaveKeyManager.x963PublicKeyToPem(rawKey)
        XCTAssertTrue(pem.hasPrefix("-----BEGIN PUBLIC KEY-----\n"))
        XCTAssertTrue(pem.hasSuffix("-----END PUBLIC KEY-----\n"))
    }
}
