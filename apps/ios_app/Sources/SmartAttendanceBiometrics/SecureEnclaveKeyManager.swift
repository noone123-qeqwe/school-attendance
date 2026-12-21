import Foundation
#if canImport(Security)
import Security
#endif
#if canImport(LocalAuthentication)
import LocalAuthentication
#endif

/// Manages EC P-256 (secp256r1) private signing keys inside Apple Keychain / Secure Enclave.
///
/// Security invariants:
/// - Access control strictly uses `[.biometryCurrentSet, .privateKeyUsage]` with
///   `kSecAttrAccessibleWhenPasscodeSetThisDeviceOnly` — NO `.devicePasscode` or `.userPresence` fallback.
/// - Keys are invalidated automatically if enrolled Touch ID fingerprints change.
/// - Exports X.509 SubjectPublicKeyInfo PEM matching the Laravel NativeBiometricAuthService format.
public final class SecureEnclaveKeyManager {
    private static let keyTagPrefix = "com.school.attendance.biometric.p256."

    /// Fixed 26-byte ASN.1 DER SubjectPublicKeyInfo header for EC P-256 (prime256v1) uncompressed 65-byte point.
    private static let ecP256SpkiHeader: [UInt8] = [
        0x30, 0x59,
        0x30, 0x13,
        0x06, 0x07, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x02, 0x01,
        0x06, 0x08, 0x2A, 0x86, 0x48, 0xCE, 0x3D, 0x03, 0x01, 0x07,
        0x03, 0x42, 0x00,
    ]

    public init() {}

    public static func keyTag(accountId: String, deviceId: String) -> Data {
        let safeAccount = accountId.replacingOccurrences(of: "[^a-zA-Z0-9_-]", with: "_", options: .regularExpression)
        let safeDevice = deviceId.replacingOccurrences(of: "[^a-zA-Z0-9_-]", with: "_", options: .regularExpression)
        return Data("\(keyTagPrefix)\(safeAccount).\(safeDevice)".utf8)
    }

    /// Canonical payload signed by the Secure Enclave key and verified by Laravel NativeBiometricAuthService.
    public static func canonicalPayload(
        purpose: String,
        userId: Int,
        deviceId: String,
        challenge: String
    ) -> String {
        return "smart-attendance-native-bio:v1|\(purpose)|\(userId)|\(deviceId.trimmingCharacters(in: .whitespacesAndNewlines))|\(challenge)"
    }

    /// Converts a raw 65-byte ANSI X9.63 uncompressed EC P-256 public key (`0x04 || x || y`)
    /// into standard PEM-encoded X.509 SubjectPublicKeyInfo.
    public static func x963PublicKeyToPem(_ rawX963: Data) throws -> String {
        guard rawX963.count == 65, rawX963.first == 0x04 else {
            throw IOSBiometricError.secureEnclaveKeyError("Expected 65-byte uncompressed EC P-256 public key.")
        }
        var spki = Data(ecP256SpkiHeader)
        spki.append(rawX963)
        let base64 = spki.base64EncodedString(options: [.lineLength64Characters, .endLineWithLineFeed])
        return "-----BEGIN PUBLIC KEY-----\n\(base64)\n-----END PUBLIC KEY-----\n"
    }

    #if canImport(Security) && canImport(LocalAuthentication)
    /// Generates (or atomically replaces) a Secure Enclave / Keychain EC P-256 key protected by `.biometryCurrentSet`.
    public func generateOrReplaceKey(accountId: String, deviceId: String) throws -> (publicKeyPem: String, hardwareBacked: Bool) {
        let tag = Self.keyTag(accountId: accountId, deviceId: deviceId)
        deleteKey(accountId: accountId, deviceId: deviceId)

        var accessError: Unmanaged<CFError>?
        guard let accessControl = SecAccessControlCreateWithFlags(
            kCFAllocatorDefault,
            kSecAttrAccessibleWhenPasscodeSetThisDeviceOnly,
            [.biometryCurrentSet, .privateKeyUsage],
            &accessError
        ) else {
            throw IOSBiometricError.secureEnclaveKeyError(
                accessError?.takeRetainedValue().localizedDescription ?? "Failed to create biometric access control."
            )
        }

        // Prefer Secure Enclave hardware key; fall back to Keychain biometric key only if SE is absent.
        let (privateKey, hardwareBacked) = try createECP256PrivateKey(tag: tag, accessControl: accessControl)

        guard let publicKey = SecKeyCopyPublicKey(privateKey) else {
            deleteKey(accountId: accountId, deviceId: deviceId)
            throw IOSBiometricError.secureEnclaveKeyError("Failed to derive EC P-256 public key.")
        }

        var exportError: Unmanaged<CFError>?
        guard let rawX963 = SecKeyCopyExternalRepresentation(publicKey, &exportError) as Data? else {
            deleteKey(accountId: accountId, deviceId: deviceId)
            throw IOSBiometricError.secureEnclaveKeyError(
                exportError?.takeRetainedValue().localizedDescription ?? "Failed to export public key."
            )
        }

        let pem = try Self.x963PublicKeyToPem(rawX963)
        return (pem, hardwareBacked)
    }

    /// Signs a server-issued canonical challenge using Touch ID biometric-only policy (NO passcode fallback).
    public func signCanonicalChallenge(
        accountId: String,
        deviceId: String,
        canonicalPayload: String,
        localizedReason: String = "Confirm your Touch ID fingerprint to sign this verification challenge."
    ) throws -> String {
        let context = LAContext()
        context.localizedFallbackTitle = "" // Strictly prohibit device passcode fallback.

        var evalError: NSError?
        guard context.canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: &evalError) else {
            throw mapSecurityOrLAError(evalError)
        }
        guard context.biometryType == .touchID else {
            throw context.biometryType == .faceID
                ? IOSBiometricError.faceIDNotAllowedForFingerprintOnly
                : IOSBiometricError.fingerprintUnavailable(reason: "Touch ID hardware is required.")
        }

        let tag = Self.keyTag(accountId: accountId, deviceId: deviceId)
        let query: [String: Any] = [
            kSecClass as String: kSecClassKey,
            kSecAttrApplicationTag as String: tag,
            kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
            kSecReturnRef as String: true,
            kSecUseAuthenticationContext as String: context,
            kSecUseOperationPrompt as String: localizedReason,
        ]

        var item: CFTypeRef?
        let status = SecItemCopyMatching(query as CFDictionary, &item)
        guard status == errSecSuccess, let keyObj = item else {
            throw IOSBiometricError.secureEnclaveKeyError("Biometric signing key not found or invalidated (status \(status)).")
        }
        let privateKey = keyObj as! SecKey

        let payloadData = Data(canonicalPayload.utf8)
        var signError: Unmanaged<CFError>?
        guard let signature = SecKeyCreateSignature(
            privateKey,
            .ecdsaSignatureMessageX962SHA256,
            payloadData as CFData,
            &signError
        ) as Data? else {
            let err = signError?.takeRetainedValue() as Error? as NSError?
            throw mapSecurityOrLAError(err)
        }

        return signature.base64EncodedString()
    }

    public func deleteKey(accountId: String, deviceId: String) {
        let tag = Self.keyTag(accountId: accountId, deviceId: deviceId)
        let query: [String: Any] = [
            kSecClass as String: kSecClassKey,
            kSecAttrApplicationTag as String: tag,
            kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
        ]
        SecItemDelete(query as CFDictionary)
    }

    private func createECP256PrivateKey(tag: Data, accessControl: SecAccessControl) throws -> (SecKey, Bool) {
        let seAttributes: [String: Any] = [
            kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
            kSecAttrKeySizeInBits as String: 256,
            kSecAttrTokenID as String: kSecAttrTokenIDSecureEnclave,
            kSecPrivateKeyAttrs as String: [
                kSecAttrIsPermanent as String: true,
                kSecAttrApplicationTag as String: tag,
                kSecAttrAccessControl as String: accessControl,
            ],
        ]

        var error: Unmanaged<CFError>?
        if let seKey = SecKeyCreateRandomKey(seAttributes as CFDictionary, &error) {
            return (seKey, true)
        }

        // Non-Secure-Enclave fallback (e.g. simulator) still enforces Keychain biometric ACL
        // and truthfully reports hardwareBacked = false.
        let kcAttributes: [String: Any] = [
            kSecAttrKeyType as String: kSecAttrKeyTypeECSECPrimeRandom,
            kSecAttrKeySizeInBits as String: 256,
            kSecPrivateKeyAttrs as String: [
                kSecAttrIsPermanent as String: true,
                kSecAttrApplicationTag as String: tag,
                kSecAttrAccessControl as String: accessControl,
            ],
        ]
        var kcError: Unmanaged<CFError>?
        guard let kcKey = SecKeyCreateRandomKey(kcAttributes as CFDictionary, &kcError) else {
            throw IOSBiometricError.secureEnclaveKeyError(
                kcError?.takeRetainedValue().localizedDescription ?? "Unable to generate EC P-256 key."
            )
        }
        return (kcKey, false)
    }

    private func mapSecurityOrLAError(_ error: NSError?) -> IOSBiometricError {
        guard let error = error else { return .authenticationFailed }
        switch error.code {
        case LAError.userCancel.rawValue, LAError.systemCancel.rawValue, LAError.appCancel.rawValue, Int(errSecUserCanceled):
            return .userCancelled
        case LAError.biometryLockout.rawValue:
            return .biometryLockedOut
        case LAError.biometryNotEnrolled.rawValue:
            return .biometryNotEnrolled
        default:
            return .authenticationFailed
        }
    }
    #endif
}
