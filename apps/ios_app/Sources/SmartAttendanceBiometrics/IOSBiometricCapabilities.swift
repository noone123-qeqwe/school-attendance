import Foundation
#if canImport(LocalAuthentication)
import LocalAuthentication
#endif

/// Modality classification aligned with the Smart Attendance backend.
public enum BiometricAuthModality: String, Codable, Equatable {
    case fingerprintOnly = "fingerprint_only"
    case deviceBiometric = "device_biometric"
    case unavailable = "unavailable"
}

/// Device hardware biometry type reported by Apple's LocalAuthentication framework.
public enum IOSBiometryHardwareType: String, Codable, Equatable {
    case touchID = "touch_id"
    case faceID = "face_id"
    case opticID = "optic_id"
    case none = "none"
}

/// Strict, non-fallback evaluation failure reasons.
public enum IOSBiometricError: Error, Equatable {
    case fingerprintUnavailable(reason: String)
    case faceIDNotAllowedForFingerprintOnly
    case biometryNotEnrolled
    case biometryLockedOut
    case userCancelled
    case authenticationFailed
    case secureEnclaveKeyError(String)
    case invalidChallenge
    case networkError(String)
}

/// Snapshot of iOS strict fingerprint-only capabilities.
public struct IOSBiometricCapabilityReport: Codable, Equatable {
    public let platform: String
    public let biometryType: IOSBiometryHardwareType
    public let authModality: BiometricAuthModality
    public let modalityEvidence: String
    public let strictFingerprintOnlyAvailable: Bool
    public let passcodeFallbackEnabled: Bool
    public let enrollmentStatus: String
    public let availabilityStatus: String
    public let unavailableReason: String?

    /// Serializes into the unified cross-platform diagnostic JSON schema consumed by WebView JS.
    public func toDiagnosticJSON() -> String {
        let hardwareStatus: String = biometryType == .touchID ? "available" : "unavailable"
        let authMode: String
        let authStatus: String

        if strictFingerprintOnlyAvailable {
            authMode = "fingerprint-only"
            authStatus = "available"
        } else if biometryType == .faceID || biometryType == .opticID {
            authMode = "general-biometric"
            authStatus = "general-only"
        } else if enrollmentStatus == "not-enrolled" {
            authMode = "none"
            authStatus = "unavailable"
        } else {
            authMode = "none"
            authStatus = availabilityStatus
        }

        let payload: [String: Any] = [
            "platform": "ios-native",
            "biometryType": biometryType.rawValue,
            "passcodeFallbackEnabled": false,
            "fingerprint": [
                "hardware": [
                    "status": hardwareStatus,
                    "feature": biometryType == .touchID ? "YES" : "NO",
                    "biometryType": biometryType.rawValue,
                ],
                "enrollment": [
                    "status": enrollmentStatus,
                ],
                "authentication": [
                    "status": authStatus,
                    "mode": authMode,
                    "modalityEvidence": modalityEvidence,
                    "passcodeFallbackEnabled": false,
                    "unavailableReason": unavailableReason ?? "",
                ],
            ],
        ]

        guard let data = try? JSONSerialization.data(withJSONObject: payload, options: []),
              let json = String(data: data, encoding: .utf8) else {
            return "{}"
        }
        return json
    }
}

/// Abstraction over LAContext so unit tests can exhaustively verify Touch ID, Face ID,
/// lockout, not-enrolled, and cancellation without physical hardware.
public protocol BiometryContextProviding {
    func canEvaluateBiometricsOnly() -> (canEvaluate: Bool, biometryType: IOSBiometryHardwareType, errorCode: Int?)
    func evaluateBiometricsOnly(localizedReason: String) async throws
}

#if canImport(LocalAuthentication)
public final class SystemLocalAuthContextProvider: BiometryContextProviding {
    public init() {}

    public func canEvaluateBiometricsOnly() -> (canEvaluate: Bool, biometryType: IOSBiometryHardwareType, errorCode: Int?) {
        let context = LAContext()
        // Never allow device passcode fallback.
        context.localizedFallbackTitle = ""
        var authError: NSError?
        let allowed = context.canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: &authError)
        let type = Self.mapBiometryType(context.biometryType)
        return (allowed, type, authError?.code)
    }

    public func evaluateBiometricsOnly(localizedReason: String) async throws {
        let context = LAContext()
        // Empty fallback title removes the "Enter Password / Passcode" fallback button.
        context.localizedFallbackTitle = ""

        var checkError: NSError?
        guard context.canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: &checkError) else {
            throw Self.mapLAErrorCode(checkError?.code)
        }

        // Strict Touch ID guard: never silently authenticate with Face ID when fingerprint-only is requested.
        guard context.biometryType == .touchID else {
            if context.biometryType == .faceID {
                throw IOSBiometricError.faceIDNotAllowedForFingerprintOnly
            }
            throw IOSBiometricError.fingerprintUnavailable(
                reason: "Touch ID hardware is not available on this iOS device."
            )
        }

        return try await withCheckedThrowingContinuation { continuation in
            context.evaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, localizedReason: localizedReason) { success, error in
                if success {
                    continuation.resume(returning: ())
                } else {
                    let nsError = error as NSError?
                    continuation.resume(throwing: Self.mapLAErrorCode(nsError?.code))
                }
            }
        }
    }

    private static func mapBiometryType(_ type: LABiometryType) -> IOSBiometryHardwareType {
        switch type {
        case .touchID:
            return .touchID
        case .faceID:
            return .faceID
        default:
            #if os(visionOS)
            if type == .opticID { return .opticID }
            #endif
            return .none
        }
    }

    private static func mapLAErrorCode(_ code: Int?) -> IOSBiometricError {
        guard let code = code else { return .authenticationFailed }
        switch code {
        case LAError.biometryNotEnrolled.rawValue:
            return .biometryNotEnrolled
        case LAError.biometryLockout.rawValue:
            return .biometryLockedOut
        case LAError.userCancel.rawValue, LAError.appCancel.rawValue, LAError.systemCancel.rawValue:
            return .userCancelled
        case LAError.biometryNotAvailable.rawValue:
            return .fingerprintUnavailable(reason: "Touch ID is unavailable on this device.")
        default:
            return .authenticationFailed
        }
    }
}
#endif

/// Strict iOS fingerprint-only evaluator.
/// Enables Fingerprint Verification ONLY when `LAContext.biometryType == .touchID` and
/// `.deviceOwnerAuthenticationWithBiometrics` (without passcode fallback) is available.
public final class IOSBiometricCapabilities {
    public static let laErrorBiometryNotEnrolled = -7
    public static let laErrorBiometryLockout = -8
    public static let laErrorBiometryNotAvailable = -6

    private let provider: BiometryContextProviding

    public init(provider: BiometryContextProviding) {
        self.provider = provider
    }

    #if canImport(LocalAuthentication)
    public convenience init() {
        self.init(provider: SystemLocalAuthContextProvider())
    }
    #endif

    public func inspect() -> IOSBiometricCapabilityReport {
        let eval = provider.canEvaluateBiometricsOnly()

        switch eval.biometryType {
        case .touchID:
            if eval.canEvaluate {
                return IOSBiometricCapabilityReport(
                    platform: "ios",
                    biometryType: .touchID,
                    authModality: .fingerprintOnly,
                    modalityEvidence: "ios_touch_id_secure_enclave",
                    strictFingerprintOnlyAvailable: true,
                    passcodeFallbackEnabled: false,
                    enrollmentStatus: "enrolled",
                    availabilityStatus: "available",
                    unavailableReason: nil
                )
            }

            if eval.errorCode == Self.laErrorBiometryNotEnrolled {
                return IOSBiometricCapabilityReport(
                    platform: "ios",
                    biometryType: .touchID,
                    authModality: .unavailable,
                    modalityEvidence: "none",
                    strictFingerprintOnlyAvailable: false,
                    passcodeFallbackEnabled: false,
                    enrollmentStatus: "not-enrolled",
                    availabilityStatus: "unavailable",
                    unavailableReason: "No fingerprints are enrolled in Touch ID. Enroll a fingerprint in iOS Settings or use your password."
                )
            }

            if eval.errorCode == Self.laErrorBiometryLockout {
                return IOSBiometricCapabilityReport(
                    platform: "ios",
                    biometryType: .touchID,
                    authModality: .unavailable,
                    modalityEvidence: "none",
                    strictFingerprintOnlyAvailable: false,
                    passcodeFallbackEnabled: false,
                    enrollmentStatus: "enrolled",
                    availabilityStatus: "temporarily-unavailable",
                    unavailableReason: "Touch ID is temporarily locked out. Sign in with your account password instead."
                )
            }

            return IOSBiometricCapabilityReport(
                platform: "ios",
                biometryType: .touchID,
                authModality: .unavailable,
                modalityEvidence: "none",
                strictFingerprintOnlyAvailable: false,
                passcodeFallbackEnabled: false,
                enrollmentStatus: "unknown",
                availabilityStatus: "unavailable",
                unavailableReason: "Touch ID is currently unavailable. Sign in with your account password."
            )

        case .faceID:
            // Face ID-only devices MUST NEVER expose or substitute Fingerprint Verification.
            return IOSBiometricCapabilityReport(
                platform: "ios",
                biometryType: .faceID,
                authModality: eval.canEvaluate ? .deviceBiometric : .unavailable,
                modalityEvidence: eval.canEvaluate ? "ios_face_id" : "none",
                strictFingerprintOnlyAvailable: false,
                passcodeFallbackEnabled: false,
                enrollmentStatus: "not-applicable",
                availabilityStatus: "general-only",
                unavailableReason: "Fingerprint-only authentication is unavailable on Face ID devices. Use your account password instead."
            )

        case .opticID:
            return IOSBiometricCapabilityReport(
                platform: "ios",
                biometryType: .opticID,
                authModality: .unavailable,
                modalityEvidence: "none",
                strictFingerprintOnlyAvailable: false,
                passcodeFallbackEnabled: false,
                enrollmentStatus: "not-applicable",
                availabilityStatus: "unavailable",
                unavailableReason: "Fingerprint-only authentication is unavailable on this device. Use your account password."
            )

        case .none:
            return IOSBiometricCapabilityReport(
                platform: "ios",
                biometryType: .none,
                authModality: .unavailable,
                modalityEvidence: "none",
                strictFingerprintOnlyAvailable: false,
                passcodeFallbackEnabled: false,
                enrollmentStatus: "unknown",
                availabilityStatus: "unavailable",
                unavailableReason: "This iOS device does not have Touch ID fingerprint hardware. Use your account password."
            )
        }
    }
}
