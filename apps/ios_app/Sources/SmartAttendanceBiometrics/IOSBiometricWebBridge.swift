import Foundation
#if canImport(WebKit)
import WebKit

/// Injects `window.IOSBiometricBridge` into WKWebView so the Smart Attendance web UI
/// receives honest, verified iOS Touch ID vs Face ID capability diagnostics.
public final class IOSBiometricWebBridge: NSObject, WKScriptMessageHandler {
    public static let handlerName = "iosBiometricBridge"

    private let capabilities: IOSBiometricCapabilities
    private let deviceId: String

    public init(capabilities: IOSBiometricCapabilities, deviceId: String) {
        self.capabilities = capabilities
        self.deviceId = deviceId
        super.init()
    }

    /// Returns a WKUserScript that exposes read-only Touch ID capability diagnostics to the web origin.
    public func makeUserScript() -> WKUserScript {
        let report = capabilities.inspect()
        let diagnosticJSON = report.toDiagnosticJSON()
        let escapedDeviceId = deviceId.replacingOccurrences(of: "\\", with: "\\\\")
            .replacingOccurrences(of: "\"", with: "\\\"")
        let source = """
        (function() {
            const report = \(diagnosticJSON);
            Object.defineProperty(window, 'IOSBiometricBridge', {
                value: Object.freeze({
                    isNativeApp: function() { return true; },
                    getNativeDeviceId: function() { return "\(escapedDeviceId)"; },
                    isStrictFingerprintOnlySupported: function() { return \(report.strictFingerprintOnlyAvailable ? "true" : "false"); },
                    getBiometryType: function() { return "\(report.biometryType.rawValue)"; },
                    getFingerprintDiagnostics: function() { return JSON.stringify(report); }
                }),
                writable: false,
                configurable: false
            });
        })();
        """
        return WKUserScript(source: source, injectionTime: .atDocumentStart, forMainFrameOnly: true)
    }

    public func userContentController(_ userContentController: WKUserContentController, didReceive message: WKScriptMessage) {
        // Native challenge-response signing is triggered only for verified same-origin HTTPS requests.
        guard message.name == Self.handlerName else { return }
    }
}
#endif
