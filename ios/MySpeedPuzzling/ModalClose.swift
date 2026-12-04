import HotwireNative
import UIKit
import WebKit

/// The app's web screens (AppDelegate `defaultViewController`): Hotwire's own, with a close (✕) on sheets instead of
/// its Done - on iOS 26 Done is a tinted checkmark in a brand-red circle, which reads as "confirm" on the menu sheet
/// and the sign-in sheet, where nothing is confirmed (Jan's review 2026-12-02). Android's sheets show ✕ too.
///
/// Night 2026-12-04 (native-chrome.md): sheets show the grabber where they can be swiped away, the loading spinner
/// waits a moment (a fast page never flashes it), and every render is posted for the launch cover (LaunchCover.swift).
final class MspWebViewController: HotwireWebViewController {
    /// The spinner shows only when a page takes longer than this
    static let spinnerDelay: TimeInterval = 0.35

    private var pendingSpinner: DispatchWorkItem?

    override func viewDidLoad() {
        super.viewDidLoad()

        guard isSheetRoot else { return }

        let close = UIBarButtonItem(systemItem: .close, primaryAction: UIAction { [weak self] _ in
            self?.dismiss(animated: true)
        })
        // The system close item carries its own localized "Close" for VoiceOver
        navigationItem.rightBarButtonItem = close
    }

    override func viewWillAppear(_ animated: Bool) {
        super.viewWillAppear(animated)
        insetUnderGlassTabBar()

        // A grabber says "swipe me down" - only on a sheet that can be swiped away (path property
        // `modal_dismiss_gesture_enabled`); the detents (`modal_style`) are Hotwire's
        if isSheetRoot, let sheet = navigationController?.sheetPresentationController {
            sheet.prefersGrabberVisible = !isModalInPresentation
        }
    }

    override func viewDidLayoutSubviews() {
        super.viewDidLayoutSubviews()
        insetUnderGlassTabBar()
    }

    override func viewSafeAreaInsetsDidChange() {
        super.viewSafeAreaInsetsDidChange()
        insetUnderGlassTabBar()
    }

    override func visitableDidActivateWebView(_ webView: WKWebView) {
        super.visitableDidActivateWebView(webView)
        insetUnderGlassTabBar()
    }

    /// iOS 26+ (GlassTabBar): the page runs under the floating tab bar, which covers its bottom strip. That strip is
    /// the web view's obscured inset (`obscuredContentInsets`: WebKit's layout viewport ends above the bar, so
    /// `position: fixed` elements stay above it) and its scroll inset (the last row scrolls up above the bar). The page
    /// sees the same viewport, `env(safe-area-inset-bottom)` included (MspWebView), as when it ended above the bar -
    /// only the glass now shows it scrolling underneath. Sheets have no bar: nothing changes there.
    private func insetUnderGlassTabBar() {
        guard edgesForExtendedLayout.contains(.bottom), #available(iOS 26.0, *), let webView = visitableView.webView else { return }
        let overlap = isSheetRoot || navigationController?.presentingViewController != nil ? 0 : tabBarOverlap
        if webView.obscuredContentInsets.bottom != overlap {
            webView.obscuredContentInsets.bottom = overlap
            // MspWebView reports its safe area net of this inset: let WebKit read it again
            webView.safeAreaInsetsDidChange()
        }
        if webView.scrollView.contentInset.bottom != overlap {
            webView.scrollView.contentInset.bottom = overlap
            webView.scrollView.verticalScrollIndicatorInsets.bottom = overlap
        }
    }

    /// How far the tab bar reaches over the tab's screens from the bottom (0 without a visible bar). Measured in the tab
    /// bar controller, whose full height a tab's screen spans - also for a tab loading in the background (TabPreload)
    private var tabBarOverlap: CGFloat {
        guard let controller = tabBarController, !controller.tabBar.isHidden else { return 0 }
        let bar = controller.tabBar.frame
        return GlassTabBar.overlap(barTop: bar.minY, barHeight: bar.height, viewHeight: controller.view.bounds.height)
    }

    override func visitableDidRender() {
        super.visitableDidRender()
        NotificationCenter.default.post(name: Self.didRender, object: self)
    }

    override func showVisitableActivityIndicator() {
        pendingSpinner?.cancel()
        let work = DispatchWorkItem { [weak self] in
            self?.visitableView.showActivityIndicator()
        }
        pendingSpinner = work
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.spinnerDelay, execute: work)
    }

    override func hideVisitableActivityIndicator() {
        pendingSpinner?.cancel()
        pendingSpinner = nil
        super.hideVisitableActivityIndicator()
    }

    /// The first screen of a presented stack (the menu sheet, the sign-in sheet)
    private var isSheetRoot: Bool {
        (presentingViewController != nil || navigationController?.presentingViewController != nil)
            && (navigationController?.viewControllers.first === self || navigationController == nil)
    }
}
