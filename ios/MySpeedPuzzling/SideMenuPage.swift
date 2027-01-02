import HotwireNative
import UIKit
import WebKit

/// The menu's own web page (`/native/side-menu`, the server leads on to the language). It is no tab: one web view with a
/// `Session` of its own, because Hotwire's Navigator always makes two and brings a stack nobody needs here. What Navigator
/// does for a tab is done here for the menu: a tapped address goes to `onProposal`, a failed or ended page loads again.
@MainActor
final class SideMenuPage: NSObject {
    /// Without a language, as the tabs' start addresses. Kept for years: apps already out ask for it
    static let path = "native/side-menu"
    /// Loaded again unseen after this time, for the moderators' numbers
    static let staleAfter: TimeInterval = 10 * 60

    private let container: UIViewController
    private let host: UIView
    private var session: Session?
    private(set) var screen: SideMenuViewController?
    private var alerts: UIController?
    private var renderedAt: Date?
    private var failed = false
    private var windowControls: CGFloat = 0

    /// A line was tapped: its address with the rules of the path configuration
    var onProposal: (VisitProposal) -> Void = { _ in }
    /// Which links leave the app: the tab in front decides, as for its own pages
    var policy: (WKNavigationAction) -> WebViewPolicyManager.Decision = { _ in .allow }

    init(in container: UIViewController, host: UIView) {
        self.container = container
        self.host = host
    }

    var webView: WKWebView? { session?.webView }

    /// There is a page to show, or one on its way
    var isUsable: Bool {
        guard let session else { return false }
        return !failed && (session.webView as? MspWebView)?.hasEnded != true
    }

    var isStale: Bool {
        !isUsable || renderedAt.map { Date().timeIntervalSince($0) > Self.staleAfter } ?? false
    }

    func loadIfNeeded() {
        if !isUsable { load() }
    }

    /// From the start, never by Turbo: also after a sign-in, another language or a new version of the site
    func load() {
        failed = false
        renderedAt = nil
        guard let session, let screen else {
            start()
            return
        }
        screen.removeErrorViewController()
        if session.topmostVisitable == nil {
            session.visit(screen, reload: true)
        } else {
            session.reload()
        }
    }

    /// The phone is short of memory: the menu goes first, the next opening loads it again
    func letGo() {
        guard let screen else { return }
        screen.willMove(toParent: nil)
        screen.view.removeFromSuperview()
        screen.removeFromParent()
        self.screen = nil
        session = nil
        alerts = nil
        renderedAt = nil
        failed = false
    }

    private func start() {
        let session = Session(webView: Hotwire.config.makeWebView())
        session.pathConfiguration = Hotwire.config.pathConfiguration
        session.delegate = self
        let alerts = UIController(delegate: self)
        session.webView.uiDelegate = alerts
        // Only one scroll view on the screen may listen to a tap on the clock (SideMenu)
        session.webView.scrollView.scrollsToTop = false

        let screen = SideMenuViewController(url: Environment.baseURL.appendingPathComponent(Self.path))
        screen.onRender = { [weak self] in self?.renderedAt = Date() }
        screen.visitableView.allowsPullToRefresh = false
        screen.additionalSafeAreaInsets.top = windowControls
        self.session = session
        self.screen = screen
        self.alerts = alerts

        // The visit first: the page appearing below is what makes it the session's topmost one
        session.visit(screen)
        container.addChild(screen)
        screen.view.translatesAutoresizingMaskIntoConstraints = false
        host.addSubview(screen.view)
        NSLayoutConstraint.activate([
            screen.view.topAnchor.constraint(equalTo: host.topAnchor),
            screen.view.bottomAnchor.constraint(equalTo: host.bottomAnchor),
            screen.view.leadingAnchor.constraint(equalTo: host.leadingAnchor),
            screen.view.trailingAnchor.constraint(equalTo: host.trailingAnchor),
        ])
        screen.didMove(toParent: container)
    }

    /// The page stays loaded and visible to itself: what can have changed since (the chosen look's word) it reads again now
    func tellOpened() {
        webView?.evaluateJavaScript("document.dispatchEvent(new Event('msp:menu-opened'))")
    }

    /// The page starts below the clock by itself, and by this below the window's three dots on an iPad
    func keepClear(of height: CGFloat) {
        windowControls = height
        guard let screen, screen.additionalSafeAreaInsets.top != height else { return }
        screen.additionalSafeAreaInsets.top = height
    }

    func scrollToTop() {
        guard let scrollView = webView?.scrollView else { return }
        scrollView.setContentOffset(CGPoint(x: 0, y: -scrollView.adjustedContentInset.top), animated: false)
    }

    /// Pure: the menu's own address, with or without a language - it stays in the menu (a language was chosen there)
    static func isMenu(_ url: URL, baseURL: URL) -> Bool {
        guard url.host == baseURL.host, url.port == baseURL.port else { return false }
        return url.path.range(of: "^/native/([a-z]{2}/)?side-menu$", options: .regularExpression) != nil
    }
}

extension SideMenuPage: SessionDelegate {
    nonisolated func session(_ session: Session, didProposeVisit proposal: VisitProposal) {
        MainActor.assumeIsolated {
            if Self.isMenu(proposal.url, baseURL: Environment.baseURL) {
                load()
            } else {
                onProposal(proposal)
            }
        }
    }

    nonisolated func session(_ session: Session, didProposeVisitToCrossOriginRedirect location: URL) {
        MainActor.assumeIsolated {
            onProposal(VisitProposal(url: location, options: VisitOptions(action: .advance), properties: Hotwire.config.pathConfiguration.properties(for: location)))
        }
    }

    nonisolated func session(_ session: Session, didFailRequestForVisitable visitable: Visitable, error: HotwireNativeError) {
        MainActor.assumeIsolated {
            failed = true
            guard let screen else { return }
            screen.removeErrorViewController()
            ErrorScreen.pendingPageURL = screen.initialVisitableURL
            screen.presentError(error) { [weak self] in self?.load() }
            ErrorScreen.pendingPageURL = nil
        }
    }

    nonisolated func session(_ session: Session, decidePolicyFor navigationAction: WKNavigationAction) -> WebViewPolicyManager.Decision {
        MainActor.assumeIsolated { policy(navigationAction) }
    }

    /// Nothing at once: iOS ends pages to get memory. `isUsable` is false now, the next opening loads it (SideMenu)
    nonisolated func sessionWebViewProcessDidTerminate(_ session: Session) {}
}

extension SideMenuPage: WKUIControllerDelegate {
    nonisolated func present(_ alert: UIAlertController, animated: Bool) {
        MainActor.assumeIsolated { container.present(alert, animated: animated) }
    }
}

/// The screen of the menu's page: Hotwire's, on the menu's ground
final class SideMenuViewController: HotwireWebViewController, HasPageLook {
    private(set) lazy var pageLook = PageLook(self)
    var onRender: () -> Void = {}

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = Palette.menuGround
        visitableView.backgroundColor = Palette.menuGround
    }

    override func visitableDidActivateWebView(_ webView: WKWebView) {
        super.visitableDidActivateWebView(webView)
        // No white before the page has drawn
        webView.isOpaque = false
        webView.backgroundColor = Palette.menuGround
        webView.scrollView.backgroundColor = Palette.menuGround
    }

    override func showVisitableActivityIndicator() {
        super.showVisitableActivityIndicator()
        pageLook.loadStarted()
    }

    override func visitableDidRender() {
        super.visitableDidRender()
        pageLook.rendered()
        onRender()
    }
}
