import Foundation
#if canImport(AVFoundation)
import AVFoundation
#endif
#if canImport(WebKit)
import WebKit
#endif

/// Canonical iOS face liveness provider identifiers matching the centralized Go backend.
public enum IOSFaceLivenessProvider: String, Codable, Sendable {
    case faceTec = "facetec"
    case awsRekognition = "aws_rekognition"
}

/// Hardware & SDK availability snapshot for iOS live face verification.
public struct IOSFaceLivenessCapabilities: Codable, Equatable, Sendable {
    public let hasFrontCamera: Bool
    public let cameraAuthorized: Bool
    public let faceTecSDKAvailable: Bool
    public let awsAmplifyLivenessAvailable: Bool

    public init(
        hasFrontCamera: Bool,
        cameraAuthorized: Bool,
        faceTecSDKAvailable: Bool,
        awsAmplifyLivenessAvailable: Bool
    ) {
        self.hasFrontCamera = hasFrontCamera
        self.cameraAuthorized = cameraAuthorized
        self.faceTecSDKAvailable = faceTecSDKAvailable
        self.awsAmplifyLivenessAvailable = awsAmplifyLivenessAvailable
    }

    public var supportedProviders: [String] {
        guard hasFrontCamera else { return [] }
        var list: [String] = []
        if faceTecSDKAvailable { list.append(IOSFaceLivenessProvider.faceTec.rawValue) }
        if awsAmplifyLivenessAvailable { list.append(IOSFaceLivenessProvider.awsRekognition.rawValue) }
        return list
    }

    /// Returns a canonical structured error code when the requested provider cannot launch natively.
    public func blockingErrorCode(for provider: String) -> String? {
        if !hasFrontCamera { return "CAMERA_NOT_AVAILABLE" }
        if !cameraAuthorized { return "CAMERA_PERMISSION_DENIED" }
        switch provider {
        case IOSFaceLivenessProvider.faceTec.rawValue:
            return faceTecSDKAvailable ? nil : "LIVENESS_SESSION_CREATION_FAILED"
        case IOSFaceLivenessProvider.awsRekognition.rawValue:
            return awsAmplifyLivenessAvailable ? nil : "LIVENESS_SESSION_CREATION_FAILED"
        default:
            return "LIVENESS_SESSION_CREATION_FAILED"
        }
    }

    public func toJSON() -> String {
        let payload: [String: Any] = [
            "platform": "ios",
            "has_front_camera": hasFrontCamera,
            "camera_permission_granted": cameraAuthorized,
            "facetec_native_sdk": faceTecSDKAvailable,
            "aws_amplify_liveness_sdk": awsAmplifyLivenessAvailable,
            "supported_providers": supportedProviders,
        ]
        guard let data = try? JSONSerialization.data(withJSONObject: payload),
              let str = String(data: data, encoding: .utf8) else {
            return "{\"platform\":\"ios\",\"supported_providers\":[]}"
        }
        return str
    }
}

/// Protocol implemented by official FaceTec iOS XCFramework or AWS Amplify Swift Liveness adapters.
/// Never accepts static camera photographs as proof of liveness.
public protocol IOSFaceLivenessAdapter: Sendable {
    var provider: IOSFaceLivenessProvider { get }
    func isAvailable() -> Bool
}

#if canImport(WebKit)
/// WKWebView bridge exposing `window.IOSFaceBiometricBridge` to the verified attendance HTTPS origin.
public final class IOSFaceLivenessWebBridge: NSObject, WKScriptMessageHandler {
    public static let handlerName = "iosFaceBiometricBridge"

    private let capabilities: IOSFaceLivenessCapabilities

    public init(capabilities: IOSFaceLivenessCapabilities) {
        self.capabilities = capabilities
        super.init()
    }

    public func makeUserScript() -> WKUserScript {
        let capsJSON = capabilities.toJSON()
        let source = """
        (function() {
            const caps = \(capsJSON);
            Object.defineProperty(window, 'IOSFaceBiometricBridge', {
                value: Object.freeze({
                    getFaceLivenessCapabilities: function() { return JSON.stringify(caps); },
                    startFaceLivenessSession: function(sessionJson) {
                        return new Promise(function(resolve) {
                            let parsed = {};
                            try { parsed = JSON.parse(sessionJson || '{}'); } catch (_) {}
                            if (!caps.has_front_camera) {
                                resolve({ error_code: 'CAMERA_NOT_AVAILABLE', message: 'No front-facing camera found on this iOS device.' });
                                return;
                            }
                            if (!caps.camera_permission_granted) {
                                resolve({ error_code: 'CAMERA_PERMISSION_DENIED', message: 'Allow camera access in iOS Settings to continue.' });
                                return;
                            }
                            if (!Array.isArray(caps.supported_providers) || !caps.supported_providers.includes(parsed.provider)) {
                                resolve({ error_code: 'LIVENESS_SESSION_CREATION_FAILED', message: 'Official iOS liveness SDK is not linked for ' + (parsed.provider || 'provider') + '.' });
                                return;
                            }
                            window.webkit?.messageHandlers?.\(Self.handlerName)?.postMessage({
                                action: 'startSession',
                                session: parsed
                            });
                        });
                    },
                    cancelFaceLivenessSession: function() {
                        window.webkit?.messageHandlers?.\(Self.handlerName)?.postMessage({ action: 'cancel' });
                    }
                }),
                writable: false,
                configurable: false
            });
        })();
        """
        return WKUserScript(source: source, injectionTime: .atDocumentStart, forMainFrameOnly: true)
    }

    public func userContentController(_ userContentController: WKUserContentController, didReceive message: WKScriptMessage) {
        guard message.name == Self.handlerName else { return }
    }
}
#endif
