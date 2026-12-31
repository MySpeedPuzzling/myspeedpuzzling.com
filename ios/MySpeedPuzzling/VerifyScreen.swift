import HotwireNative
import UIKit
import WebKit

/// Verify (docs/features/mobile-apps/native-chrome.md "Blocked by the site's protection"): the check page, opened in a
/// plain web view of the app - not a Hotwire screen (it would fail on the missing Turbo again) and not Safari. The plain
/// view shares the app's cookie store and network path, so a pass the check gives - bound to the network's address, or
/// a cookie - is one the app's own web views use at once. It loads only the URL the shell built (the failed page on our
/// site), stays on our host (the check's own frames excepted) and closes by itself as soon as it shows a page of the
/// site; then the app tries the page again.
final class VerifyViewController: UIViewController, WKNavigationDelegate {
    private let url: URL
    private let onClose: () -> Void
    private var webView: WKWebView!
    private var closed = false

    init(url: URL, onClose: @escaping () -> Void) {
        self.url = url
        self.onClose = onClose
        super.init(nibName: nil, bundle: nil)
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        fatalError("init(coder:) has not been implemented")
    }

    /// Opens Verify over whatever is in front
    static func present(url: URL, onClose: @escaping () -> Void) {
        guard let presenter = topViewController() else { return }
        let navigation = UINavigationController(rootViewController: VerifyViewController(url: url, onClose: onClose))
        navigation.modalPresentationStyle = .pageSheet
        presenter.present(navigation, animated: true)
    }

    override func viewDidLoad() {
        super.viewDidLoad()
        title = AppLanguage.text("blocked.verify.title")
        view.backgroundColor = Palette.page
        navigationItem.rightBarButtonItem = UIBarButtonItem(
            title: AppLanguage.text("blocked.verify.close"),
            style: .plain, target: self, action: #selector(closeTapped)
        )

        // The default data store = the cookie store of the app's Hotwire web views; the same user agent as theirs
        let configuration = WKWebViewConfiguration()
        configuration.websiteDataStore = .default()
        // As Hotwire's web views: an iPad would else say it is a Mac here, and be another visitor to the check
        configuration.defaultWebpagePreferences.preferredContentMode = .mobile
        configuration.applicationNameForUserAgent = Hotwire.config.userAgent
        webView = WKWebView(frame: .zero, configuration: configuration)
        webView.navigationDelegate = self
        webView.allowsLinkPreview = false
#if DEBUG
        webView.isInspectable = true
#endif
        webView.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(webView)
        NSLayoutConstraint.activate([
            webView.leadingAnchor.constraint(equalTo: view.leadingAnchor),
            webView.trailingAnchor.constraint(equalTo: view.trailingAnchor),
            webView.topAnchor.constraint(equalTo: view.safeAreaLayoutGuide.topAnchor),
            webView.bottomAnchor.constraint(equalTo: view.bottomAnchor),
        ])
        webView.load(URLRequest(url: url))
    }

    override func viewDidDisappear(_ animated: Bool) {
        super.viewDidDisappear(animated)
        // Swiped down or closed: the page is tried again either way
        if isBeingDismissed || navigationController?.isBeingDismissed == true {
            finish()
        }
    }

    @objc private func closeTapped() {
        dismiss(animated: true) { [weak self] in self?.finish() }
    }

    private func finish() {
        guard !closed else { return }
        closed = true
        BlockProbe.shared.forget()
        onClose()
    }

    func webView(_ webView: WKWebView, decidePolicyFor navigationAction: WKNavigationAction,
                 decisionHandler: @escaping (WKNavigationActionPolicy) -> Void) {
        guard navigationAction.targetFrame?.isMainFrame ?? true else {
            decisionHandler(.allow)
            return
        }
        let target = navigationAction.request.url
        if VerifyPolicy.staysInside(target, siteURL: Environment.baseURL) {
            decisionHandler(.allow)
        } else {
            // The page's support link and anything else leave the check
            if let target, ["mailto", "https"].contains(target.scheme?.lowercased() ?? "") {
                UIApplication.shared.open(target)
            }
            decisionHandler(.cancel)
        }
    }

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        webView.evaluateJavaScript(VerifyPolicy.sitePageScript) { [weak self] result, _ in
            guard let self, (result as? Bool) == true else { return }
            self.dismiss(animated: true) { self.finish() }
        }
    }

    private static func topViewController() -> UIViewController? {
        let scenes = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }
        var top = scenes.flatMap(\.windows).first(where: \.isKeyWindow)?.rootViewController
        while let presented = top?.presentedViewController {
            top = presented
        }
        return top
    }
}

enum VerifyPolicy {
    /// True once the check let the page through: the site's own layout (the meta every layout the apps visit has)
    static let sitePageScript = "document.querySelector('meta[name=\"turbo-cache-control\"]') !== null"

    /// Main-frame navigation stays on the site (scheme, host and port of the base URL) or about:blank
    static func staysInside(_ url: URL?, siteURL: URL) -> Bool {
        guard let url else { return false }
        if url.absoluteString == "about:blank" { return true }
        return url.scheme?.lowercased() == siteURL.scheme?.lowercased()
            && url.host?.lowercased() == siteURL.host?.lowercased()
            && url.port == siteURL.port
    }
}
