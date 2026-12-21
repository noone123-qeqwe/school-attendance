import Foundation

/// Challenge response returned by `/api/biometric/native/*/challenge`.
public struct NativeBiometricChallengeResponse: Codable, Equatable {
    public let success: Bool
    public let challenge: String
    public let canonicalPayload: String
    public let purpose: String
    public let deviceId: String
    public let credentialId: String?
    public let expiresIn: Int
    public let expiresAt: Int

    enum CodingKeys: String, CodingKey {
        case success
        case challenge
        case canonicalPayload = "canonical_payload"
        case purpose
        case deviceId = "device_id"
        case credentialId = "credential_id"
        case expiresIn = "expires_in"
        case expiresAt = "expires_at"
    }
}

/// Centralized challenge-response HTTP client for iOS Touch ID authentication.
/// Strictly refuses fingerprint-only flows on Face ID or non-Touch ID devices.
public final class NativeBiometricAuthClient {
    private let baseURL: URL
    private let capabilities: IOSBiometricCapabilities
    private let keyManager: SecureEnclaveKeyManager
    private let session: URLSession

    public init(
        baseURL: URL,
        capabilities: IOSBiometricCapabilities,
        keyManager: SecureEnclaveKeyManager = SecureEnclaveKeyManager(),
        session: URLSession = .shared
    ) {
        self.baseURL = baseURL
        self.capabilities = capabilities
        self.keyManager = keyManager
        self.session = session
    }

    /// Pre-flight strict check before presenting Fingerprint Verification UI or calling native auth endpoints.
    public func assertTouchIDStrictEligible() throws -> IOSBiometricCapabilityReport {
        let report = capabilities.inspect()
        guard report.strictFingerprintOnlyAvailable, report.biometryType == .touchID else {
            if report.biometryType == .faceID {
                throw IOSBiometricError.faceIDNotAllowedForFingerprintOnly
            }
            if report.enrollmentStatus == "not-enrolled" {
                throw IOSBiometricError.biometryNotEnrolled
            }
            if report.availabilityStatus == "temporarily-unavailable" {
                throw IOSBiometricError.biometryLockedOut
            }
            throw IOSBiometricError.fingerprintUnavailable(
                reason: report.unavailableReason ?? "Touch ID fingerprint verification is unavailable on this device."
            )
        }
        return report
    }

    /// Builds the registration payload after the caller obtains a Touch ID-signed proof of key possession.
    public func buildRegistrationRequestBody(
        deviceId: String,
        deviceName: String,
        publicKeyPem: String,
        hardwareBacked: Bool,
        challenge: String,
        signatureBase64: String
    ) throws -> [String: Any] {
        let report = try assertTouchIDStrictEligible()
        return [
            "device_id": deviceId,
            "device_name": deviceName,
            "platform": "ios",
            "auth_modality": BiometricAuthModality.fingerprintOnly.rawValue,
            "modality_evidence": report.modalityEvidence,
            "hardware_backed": hardwareBacked,
            "public_key": publicKeyPem,
            "challenge": challenge,
            "signature": signatureBase64,
            "attestation": [
                "biometry_type": report.biometryType.rawValue,
                "passcode_fallback_enabled": false,
                "secure_enclave": hardwareBacked,
            ],
        ]
    }

    /// Builds the cryptographic login verification payload (never sends boolean flags).
    public func buildLoginVerificationBody(
        identifier: String,
        deviceId: String,
        credentialId: String,
        challenge: String,
        signatureBase64: String
    ) throws -> [String: Any] {
        _ = try assertTouchIDStrictEligible()
        return [
            "identifier": identifier,
            "device_id": deviceId,
            "credential_id": credentialId,
            "challenge": challenge,
            "signature": signatureBase64,
            "require_fingerprint_only": true,
        ]
    }

    public func postJSON(path: String, bearerToken: String?, body: [String: Any]) async throws -> (Int, Data) {
        let url = baseURL.appendingPathComponent(path)
        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        if let token = bearerToken, !token.isEmpty {
            request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        }
        request.httpBody = try JSONSerialization.data(withJSONObject: body, options: [])
        let (data, response) = try await session.data(for: request)
        let status = (response as? HTTPURLResponse)?.statusCode ?? 0
        return (status, data)
    }
}
