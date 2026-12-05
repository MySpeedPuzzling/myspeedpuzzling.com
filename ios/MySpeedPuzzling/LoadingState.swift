import HotwireNative
import UIKit
import WebKit

/// The loading state of a web screen (Jan's F6/F7, 2026-12-05 - docs/features/mobile-apps/native-chrome.md "Loading
/// state"): the page's own white with nothing on it while a new page loads; a small brand-coral spinner in the middle of
/// the content area (below the top bar, above the tab bar) only when it takes longer than `spinnerDelay` - a fast page
/// never flashes it; the page fades in over `fadeDuration` when it arrives on that blank screen - a new screen, and a
/// reload of a screen Hotwire covers with an empty screenshot (the Add tab's re-tap: white, then the fresh form popped in
/// - Jan's "blip blink", F7). No fade where a page is on screen until the new one is there: Back (Hotwire shows the
/// screenshot it took when the screen was left), a loaded tab, a pull to refresh. Android: PageLoading.kt, the same
/// numbers.
///
/// Before, Hotwire's grey spinner was centred on the whole screen and the page popped in.
@MainActor
final class LoadingState {
    static let spinnerDelay: TimeInterval = 0.4
    static let fadeDuration: TimeInterval = 0.15
    /// The site's primary (`$primary` in assets/styles/_variables.scss; Android `msp_primary`)
    static let spinnerColor = UIColor(red: 0xFE / 255, green: 0x69 / 255, blue: 0x6A / 255, alpha: 1)

    /// A page fades in when it arrives on a blank screen: no screenshot of a page under it, no pull to refresh (the page
    /// stays visible then), and not under Reduce Motion
    nonisolated static func fades(screenshotHasPage: Bool, refreshing: Bool, reduceMotion: Bool) -> Bool {
        !screenshotHasPage && !refreshing && !reduceMotion
    }

    private let spinner: UIActivityIndicatorView = {
        let spinner = UIActivityIndicatorView(style: .medium)
        spinner.translatesAutoresizingMaskIntoConstraints = false
        spinner.color = LoadingState.spinnerColor
        spinner.hidesWhenStopped = true
        return spinner
    }()

    private weak var visitableView: VisitableView?
    private var pendingSpinner: DispatchWorkItem?
    private var hasShownPage = false
    /// Hotwire takes a screenshot of the web view when it leaves this screen and covers the screen with it until the
    /// next render; before a page was ever shown here that screenshot is empty
    private var screenshotHasPage = false

    func install(in visitableView: VisitableView) {
        self.visitableView = visitableView
        visitableView.addSubview(spinner)
        let content = visitableView.safeAreaLayoutGuide
        NSLayoutConstraint.activate([
            spinner.centerXAnchor.constraint(equalTo: content.centerXAnchor),
            spinner.centerYAnchor.constraint(equalTo: content.centerYAnchor)
        ])
    }

    /// A request started: the spinner after the delay (none while the pull-to-refresh control spins)
    func loadingStarted() {
        pendingSpinner?.cancel()
        let work = DispatchWorkItem { [weak self] in
            guard let self, let view = self.visitableView, !view.isRefreshing else { return }
            view.bringSubviewToFront(self.spinner)
            self.spinner.startAnimating()
        }
        pendingSpinner = work
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.spinnerDelay, execute: work)
    }

    func loadingEnded() {
        pendingSpinner?.cancel()
        pendingSpinner = nil
        spinner.stopAnimating()
    }

    /// The page is in the web view (Hotwire has just taken the blank screen or the screenshot away)
    func pageRendered(in webView: WKWebView?) {
        hasShownPage = true
        let refreshing = visitableView?.isRefreshing ?? false
        guard let webView, Self.fades(screenshotHasPage: screenshotHasPage, refreshing: refreshing, reduceMotion: UIAccessibility.isReduceMotionEnabled) else { return }

        webView.alpha = 0
        UIView.animate(withDuration: Self.fadeDuration, delay: 0, options: [.allowUserInteraction, .curveEaseOut]) {
            webView.alpha = 1
        }
    }

    /// The web view leaves this screen (a push over it, a tab start-over): Hotwire's screenshot of it now holds a page
    /// when one was shown
    func webViewWillLeave() {
        if hasShownPage {
            screenshotHasPage = true
        }
    }

    /// The tab's one web view arrives on this screen: a fade another screen started never leaves it see-through here
    func webViewActivated(_ webView: WKWebView) {
        webView.layer.removeAllAnimations()
        webView.alpha = 1
    }
}
