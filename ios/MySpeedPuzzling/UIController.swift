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

    /// The long-press link menu (LinkMenu.swift). WebKit asks only where the page left the callout on - in a shell with
    /// `link-menu`, links that are navigations (`_native-app.scss`); a picture outside a link keeps WebKit's own menu
    func webView(_ webView: WKWebView, contextMenuConfigurationForElement elementInfo: WKContextMenuElementInfo, completionHandler: @escaping (UIContextMenuConfiguration?) -> Void) {
        guard let url = elementInfo.linkURL else {
            completionHandler(nil)
            return
        }
        let offered = LinkMenu.offersMenu(for: url, baseURL: Environment.baseURL) {
            Hotwire.config.pathConfiguration.properties(for: $0)["link_menu"] as? Bool == false
        }
        guard offered else {
            completionHandler(LinkMenu.none)
            return
        }
        // The link's own actions live in the page (a puzzle row's Add solving, Start solving): asked for before the menu
        // shows - WebKit waits for the answer, and every path answers once (no link or a failed script: no actions)
        webView.callAsyncJavaScript(LinkMenu.pageActionsScript, arguments: ["href": url.absoluteString], in: nil, in: .defaultClient) { [weak self, weak webView] result in
            let actions = LinkMenu.pageActions(json: (try? result.get()) as? String, pageURL: webView?.url, baseURL: Environment.baseURL)
            completionHandler(LinkMenu.configuration(for: url, actions: actions, open: { [weak self] in self?.open($0) }, share: { [weak self, weak webView] in
                self?.share($0, from: webView)
            }))
        }
    }

    /// A tap on the lifted link opens it, as Open does
    func webView(_ webView: WKWebView, contextMenuForElement elementInfo: WKContextMenuElementInfo, willCommitWithAnimator animator: UIContextMenuInteractionCommitAnimating) {
        guard let url = elementInfo.linkURL else { return }
        animator.addCompletion { [weak self] in self?.open(url) }
    }

    /// As a tap: the navigator's route decisions - a page of the site pushed in the app, another site in the in-app browser
    private func open(_ url: URL) {
        (presenter as? Navigator)?.route(url)
    }

    /// From the screen in front - the tab's stack, or its sheet when one is open
    private func share(_ url: URL, from webView: WKWebView?) {
        guard let presenter = (presenter as? Navigator)?.activeNavigationController else { return }
        let sheet = UIActivityViewController(activityItems: [url], applicationActivities: nil)
        if let webView {
            sheet.popoverPresentationController?.sourceView = webView
            sheet.popoverPresentationController?.sourceRect = CGRect(x: webView.bounds.midX, y: webView.bounds.midY, width: 0, height: 0)
        }
        presenter.present(sheet, animated: true)
    }
}
