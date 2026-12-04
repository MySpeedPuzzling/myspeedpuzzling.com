import HotwireNative
import WebKit

/// The WebView's UI delegate (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP12):
/// - JavaScript `alert()` / `confirm()` (and Turbo's `data-turbo-confirm`) as native alerts with buttons in the
///   player's language - Hotwire's own say "Close" / "OK" / "Cancel" in English; a question the page marks as
///   destructive gets its verb in the destructive style (ConfirmHints, FrameGuard.swift);
/// - the camera for the web barcode scanner (getUserMedia) on our own site without WebKit's second, per-site prompt
///   on top of the system one. Any other site keeps WebKit's prompt.
/// Set on every tab's navigator by SceneController.
final class UIController: WKUIController {
    private weak var presenter: WKUIControllerDelegate?

    override init(delegate: WKUIControllerDelegate!) {
        presenter = delegate
        super.init(delegate: delegate)
    }

    override func webView(_ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping () -> Void) {
        guard let presenter else {
            completionHandler()
            return
        }
        let alert = UIAlertController(title: message, message: nil, preferredStyle: .alert)
        alert.addAction(UIAlertAction(title: NSLocalizedString("alert.ok", comment: "Alert button"), style: .default) { _ in
            completionHandler()
        })
        presenter.present(alert, animated: true)
    }

    override func webView(_ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping (Bool) -> Void) {
        guard let presenter else {
            completionHandler(false)
            return
        }
        // The action's own verb in red where the page marks the question as destructive (FrameGuard.swift ConfirmHints)
        let style = ConfirmHints.style(for: message, defaultButton: NSLocalizedString("alert.ok", comment: "Alert button"))
        let alert = UIAlertController(title: message, message: nil, preferredStyle: .alert)
        alert.addAction(UIAlertAction(title: NSLocalizedString("alert.cancel", comment: "Alert button"), style: .cancel) { _ in
            completionHandler(false)
        })
        alert.addAction(UIAlertAction(title: style.button, style: style.destructive ? .destructive : .default) { _ in
            completionHandler(true)
        })
        presenter.present(alert, animated: true)
    }

    func webView(_ webView: WKWebView, requestMediaCapturePermissionFor origin: WKSecurityOrigin, initiatedByFrame frame: WKFrameInfo, type: WKMediaCaptureType, decisionHandler: @escaping (WKPermissionDecision) -> Void) {
        // The system prompt (NSCameraUsageDescription) still asks the player once; this only skips WebKit's own
        decisionHandler(origin.host == Environment.baseURL.host ? .grant : .prompt)
    }
}
