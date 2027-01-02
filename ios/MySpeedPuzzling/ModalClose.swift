import HotwireNative
import UIKit
import WebKit

/// The app's web screens (AppDelegate `defaultViewController`): Hotwire's own, with a close (✕) on sheets instead of
/// its Done - on iOS 26 Done is a tinted checkmark in a brand-red circle, which reads as "confirm" on the menu sheet
/// and the sign-in sheet, where nothing is confirmed (Jan's review 2026-12-02). Android's sheets show ✕ too.
///
/// Night 2026-12-04 (native-chrome.md): sheets show the grabber where they can be swiped away, and every render is
/// posted for the launch cover (LaunchCover.swift). The loading logo and the page's fade-in: LoadingState.swift.
final class MspWebViewController: HotwireWebViewController, HasPageLook {
    private(set) lazy var pageLook = PageLook(self)
    private let loading = LoadingState()
    /// The top bar's buttons put in before the page connected (NavBarPrefill), until NavButtonComponent adopts them
    private var navBarPrefill: NavBarItems?
    private var didPrefillNavBar = false
    /// How far this screen's visit got, for the stuck-screen report (StuckScreen.swift)
    private var visitStage = StuckVisitStage.proposed
    /// Sheet opened/closed breadcrumbs (CrashReporting), once each
    private var announcedSheet = false
    private var sheetClosing = false
    /// Leaving this page for another tab would have lost something not saved (MeTab.swift); nil: it has not answered yet
    private(set) var hadUnsavedWork: Bool? = false
    /// No page in front after 30 s: one report (StuckScreen.swift, crash-reporting.md)
    private lazy var stuckWatch = StuckScreenWatch(
        isInFront: { [weak self] in self?.isInFront ?? false },
        report: { [weak self] waited in self?.reportStuck(waited: waited) }
    )
    /// Left without the web view: a picture of the page, which loads itself again (RevealedPage.swift)
    private lazy var lostPage = LostPage(
        verdict: { [weak self] loads in
            guard let self else { return .fine }
            return LostPage.verdict(
                hasWebView: visitableView.webView != nil,
                inWindow: isViewLoaded && view.window != nil,
                inFront: isInFront,
                moving: navigationController?.transitionCoordinator != nil,
                showsError: ErrorScreen.isShown(on: self),
                loads: loads
            )
        },
        load: { [weak self] in self?.loadLostPage() }
    )

    /// How wide the window was when the web view left this screen, and Hotwire took a picture of its page
    private var widthLeft: CGFloat?

    /// The page has something that is not saved (LeaveGuardComponent): the ✕ and pulling the sheet down ask it first
    private var asksBeforeClose: (() -> Void)?
    /// The sheet could be pulled down before its page held it
    private var couldBePulledDown = false

    /// How Hotwire held this screen when it appeared last, for the lost-page report
    private var holdAtAppear: RevealedPage.Hold?
    /// It was given the live session again and its page has not rendered since - kept over a cancelled swipe back, after which
    /// it appears as `live`
    private var reattachment: RevealedPage.Reattachment?

    /// A page that counts as loaded and has nothing in it (EmptyPage.swift)
    private lazy var emptyPage = EmptyPageWatch(
        page: { [weak self] in
            guard let self, UIApplication.shared.applicationState == .active, self.isInFront, self.loading.pageOnScreen, !ErrorScreen.isShown(on: self),
                  let webView = self.visitableView.webView as? MspWebView, !webView.hasEnded, !webView.isLoading else { return nil }
            return (webView, self.currentVisitableURL)
        },
        loadAgain: { [weak self] in
            guard let self, let session = RevealedPage.session(of: self) else { return }
            session.visit(self, reload: true)
        }
    )

    override func viewDidLoad() {
        super.viewDidLoad()
        paintGround()
        loading.install(in: visitableView)
        // An iPad's window got narrow or wide: the tabs change their place, and with them the room the page has
        registerForTraitChanges([UITraitHorizontalSizeClass.self]) { (page: MspWebViewController, _) in
            BarMiddlePlace.settle(on: page)
            page.insetUnderGlassBars()
        }

        guard isSheetRoot else { return }

        let close = UIBarButtonItem(systemItem: .close, primaryAction: UIAction { [weak self] _ in
            guard let self else { return }
            if let asksBeforeClose { asksBeforeClose() } else { dismiss(animated: true) }
        })
        // The system close item carries its own localized "Close" for VoiceOver
        navigationItem.rightBarButtonItem = close
    }

    override func viewWillAppear(_ animated: Bool) {
        holdAtAppear = RevealedPage.hold(of: self)
        reattachment = RevealedPage.reattach(self, hold: holdAtAppear) ?? reattachment
        // The template, never the path itself: paths carry tokens
        LostPage.logger.debug("appears \(DiagnosticsScrubber.pathTemplate(of: self.initialVisitableURL), privacy: .public): \(self.reattachment?.rawValue ?? self.holdAtAppear?.rawValue ?? "-", privacy: .public), reason \(String(describing: self.appearReason), privacy: .public)")
        // Before Hotwire shows its picture of the page: one of another width would flash in an iPad's resized window
        if let widthLeft, let width = navigationController?.view.bounds.width, width != widthLeft {
            visitableView.clearScreenshot()
            loading.pictureTakenAway()
        }
        widthLeft = nil
        super.viewWillAppear(animated)
        pageLook.wear()
        pageLook.coverOldPicture()
        // A sheet's page never runs under its bar (GlassTopBar): the path configuration decided it when the screen was
        // made, this catches a page of the default context shown inside a sheet's stack
        if isPresentedStack, edgesForExtendedLayout.contains(.top) {
            edgesForExtendedLayout.remove(.top)
            // Nor its glass look: applySheet below sets the sheet's own only on an item without one
            navigationItem.standardAppearance = nil
            navigationItem.scrollEdgeAppearance = nil
            navigationItem.compactAppearance = nil
            navigationItem.compactScrollEdgeAppearance = nil
            navigationController?.view.setNeedsLayout()
        }
        insetUnderGlassBars()

        // A sheet's top strip is the page's white, not the sheet's glass (TopBar.swift TopBarAppearance)
        if isPresentedStack {
            TopBarAppearance.applySheet(to: self)
        }

        // Before the push animates: the new screen comes in with its tab's buttons, not an empty bar (NavBarPrefill)
        if !didPrefillNavBar {
            didPrefillNavBar = true
            navBarPrefill = NavBarPrefill.prefill(self)
        }

        // A grabber says "swipe me down" - only on a sheet that can be swiped away (path property
        // `modal_dismiss_gesture_enabled`); the detents (`modal_style`) are Hotwire's
        if isSheetRoot, let sheet = navigationController?.sheetPresentationController {
            sheet.prefersGrabberVisible = !isModalInPresentation || couldBePulledDown
        }
    }

    override func viewDidAppear(_ animated: Bool) {
        super.viewDidAppear(animated)
        // Again: a Back swipe that was let go had announced the page below
        pageLook.wear()
        if isSheetRoot, !announcedSheet {
            announcedSheet = true
            CrashReporting.breadcrumb("sheet", "sheet opened \(DiagnosticsScrubber.pathTemplate(of: initialVisitableURL))")
        }
        stuckWatch.screenAppeared()
        // Not behind the error screen (back from another tab or a sheet)
        if !ErrorScreen.isShown(on: self) { loading.screenAppeared() }
        lostPage.check()
        loadEndedPage()
        emptyPage.appeared()
    }

    override func viewWillDisappear(_ animated: Bool) {
        super.viewWillDisappear(animated)
        // Only while it goes is the sheet "being dismissed"; once gone it has no presenter to tell
        sheetClosing = announcedSheet && (navigationController?.isBeingDismissed == true || isBeingDismissed)
        // Still the top of its stack: the tab goes, not the page
        if navigationController?.topViewController === self, MeTab.holds(self) { askForUnsavedWork() }
    }

    /// While held, a sheet pulled down springs back and the page is asked; nil: the ✕ and the pull close at once, as before
    func holdClose(_ ask: (() -> Void)?) {
        let held = asksBeforeClose != nil
        asksBeforeClose = ask
        guard held != (ask != nil) else { return }
        if ask == nil {
            isModalInPresentation = !couldBePulledDown
            couldBePulledDown = false
        } else {
            couldBePulledDown = !isModalInPresentation
            isModalInPresentation = true
            navigationController?.presentationController?.delegate = self
        }
    }

    /// A page whose process ended answers with an error: a no
    private func askForUnsavedWork() {
        guard let webView = visitableView.webView else {
            hadUnsavedWork = false
            return
        }
        hadUnsavedWork = nil
        webView.evaluateJavaScript(MeTab.question) { [weak self] answer, _ in
            self?.hadUnsavedWork = answer as? Bool == true
        }
    }

    override func viewDidDisappear(_ animated: Bool) {
        super.viewDidDisappear(animated)
        emptyPage.disappeared()
        stuckWatch.screenDisappeared()
        if sheetClosing {
            sheetClosing = false
            announcedSheet = false
            CrashReporting.breadcrumb("sheet", "sheet closed \(DiagnosticsScrubber.pathTemplate(of: initialVisitableURL))")
        }
    }

    override func viewDidLayoutSubviews() {
        super.viewDidLayoutSubviews()
        insetUnderGlassBars()
        if isPresentedStack, navigationController?.topViewController === self {
            TopBarAppearance.applySheet(to: self)
        }
    }

    override func viewSafeAreaInsetsDidChange() {
        super.viewSafeAreaInsetsDidChange()
        insetUnderGlassBars()
    }

    override func visitableWillDeactivateWebView() {
        widthLeft = navigationController?.view.bounds.width
        loading.webViewWillLeave()
        super.visitableWillDeactivateWebView()
        lostPage.check()
    }

    private func loadLostPage() {
        guard let session = RevealedPage.session(of: self) else { return }
        let path = DiagnosticsScrubber.pathTemplate(of: currentVisitableURL)
        let hold = reattachment?.rawValue ?? holdAtAppear?.rawValue ?? "unknown"
        LostPage.logger.warning("lost its page, loads again: \(path, privacy: .public), held: \(hold, privacy: .public)")
        CrashReporting.reportLostPage(path: path, hold: hold)
        session.visit(self, reload: true)
        // Hotwire's topmost page is the one that appeared last - told here, as no transition will
        session.visitableViewDidAppear(self)
    }

    override func visitableDidActivateWebView(_ webView: WKWebView) {
        super.visitableDidActivateWebView(webView)
        visitStage = .started
        loading.webViewActivated(webView)
        paintGround(of: webView)
        insetUnderGlassBars()
    }

    /// iOS ended this page's web process and nothing loaded it since: from the start, as after a launch (EndedPage)
    private func loadEndedPage() {
        guard let webView = visitableView.webView as? MspWebView,
              EndedPage.loads(hasEnded: webView.hasEnded, showsError: ErrorScreen.isShown(on: self)),
              let session = RevealedPage.session(of: webView) else { return }
        CrashReporting.breadcrumb("webview", "ended page loads again \(DiagnosticsScrubber.pathTemplate(of: currentVisitableURL))")
        session.visit(self, reload: true)
        // As for a lost page: Hotwire's topmost page is the one that appeared last
        session.visitableViewDidAppear(self)
    }

    /// The page ended again right after it came back (EndedPageLoop): the error screen, whose Try again loads it from the
    /// start - never again by itself
    func showEndedAgain() {
        CrashReporting.breadcrumb("webview", "page keeps ending, error screen \(DiagnosticsScrubber.pathTemplate(of: currentVisitableURL))", level: .warning)
        Self.showError?(self, .pageKeepsEnding) { [weak self] in
            guard let self, let session = RevealedPage.session(of: self) else { return }
            session.visit(self, reload: true)
            // As for a lost page: Hotwire's topmost page is the one that appeared last
            session.visitableViewDidAppear(self)
        }
    }

    /// Set by SceneController: the error screen over a page, as after a visit that failed
    static var showError: ((MspWebViewController, HotwireNativeError, @escaping () -> Void) -> Void)?

    private func insetUnderGlassBars() {
        insetUnderGlassTopBar()
        insetUnderGlassTabBar()
        settleTopEdge()
    }

    private func settleTopEdge() {
        // Before it is loaded it may be a sheet's screen that does not know it yet (insetUnderGlassTopBar)
        guard #available(iOS 26.0, *), isViewLoaded, let webView = visitableView.webView else { return }
        GlassTopBar.settleEdge(of: webView.scrollView, runsUnderBar: edgesForExtendedLayout.contains(.top),
                               tabsAtTop: tabBarController.map { TabsPlace.isAtTop(in: $0) } ?? false)
    }

    /// iOS 26+ (GlassTopBar): a tab's page runs under the Liquid Glass top bar. Its strip (status bar + bar) is the web
    /// view's obscured inset - `position: fixed` / `sticky` with `top: 0` docks right under the bar - and its scroll
    /// inset - the page's top sits below the bar at rest. Set by every screen that gets the stack's one web view, 0 on a
    /// screen that does not run under the bar, so no value is carried over from the screen before.
    ///
    /// Written only when the bar's overlap changes, the web view's obscured inset being the remembered last value - not
    /// re-derived on every layout pass: a refreshing pull-to-refresh changes the adjusted inset, and the page must not be
    /// snapped. Nothing is written while the overlap is unknown, so the shared web view's insets never flip 116 → 0 → 116
    /// on a push while the earlier page is still in it (WebKit could shift its scroll position, Turbo keep that for Back).
    private func insetUnderGlassTopBar() {
        // Never `view` before it is loaded: a sheet's screen gets the web view before it is presented, and loading its
        // view then runs viewDidLoad too early to see the sheet - the ☰ menu lost its close (✕)
        guard #available(iOS 26.0, *), isViewLoaded, let webView = visitableView.webView,
              let overlap = GlassTopBar.overlap(runsUnderBar: edgesForExtendedLayout.contains(.top), safeAreaTop: view.safeAreaInsets.top),
              webView.obscuredContentInsets.top != overlap else { return }

        let scrollView = webView.scrollView
        // A page at its top stays at its top: a tab loaded in the background (TabPreload) has no safe area until it is
        // shown, so its page loaded without the inset - it would sit under the bar once the inset arrives
        let atTop = GlassTopBar.isAtTop(offset: scrollView.contentOffset.y, adjustedTop: scrollView.adjustedContentInset.top)
        webView.obscuredContentInsets.top = overlap
        (webView as? MspWebView)?.moveTopStrip()
        // MspWebView reports its safe area net of this inset: let WebKit read it again
        webView.safeAreaInsetsDidChange()
        let automatic = scrollView.adjustedContentInset.top - scrollView.contentInset.top
        let inset = GlassTopBar.scrollInset(overlap: overlap, automatic: automatic)
        scrollView.contentInset.top = inset
        scrollView.verticalScrollIndicatorInsets.top = inset
        if atTop {
            scrollView.contentOffset.y = -scrollView.adjustedContentInset.top
        }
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

    /// How far the tab bar reaches over the tab's screens from the bottom (0 without a visible bar, and with the tabs at the top
    /// of an iPad's window). Measured in the tab
    /// bar controller, whose full height a tab's screen spans - also for a tab loading in the background (TabPreload)
    private var tabBarOverlap: CGFloat {
        guard let controller = tabBarController, !controller.tabBar.isHidden, !TabsPlace.isAtTop(in: controller) else { return 0 }
        let bar = controller.tabBar.frame
        return GlassTabBar.overlap(barTop: bar.minY, barHeight: bar.height, viewHeight: controller.view.bounds.height)
    }

    override func visitableDidRender() {
        super.visitableDidRender()
        BarMiddlePlace.settle(on: self)
        loading.pageRendered(in: visitableView.webView)
        PageName.rendered(visitableView.webView?.url, on: navigationItem)
        pageLook.rendered()
        pageCoversGround()
        NotificationCenter.default.post(name: Self.didRender, object: self)
        stuckWatch.finish()
        lostPage.rendered()
        if reattachment != nil {
            reattachment = nil
            holdAtAppear = RevealedPage.hold(of: self)
        }
        emptyPage.shown()
        CrashReporting.visit("rendered", url: currentVisitableURL)

        // A page without the `button` component (no `connect` coming) keeps no buttons it cannot answer
        if navBarPrefill != nil {
            DispatchQueue.main.asyncAfter(deadline: .now() + NavBarPrefill.noConnectDelay) { [weak self] in
                self?.dropNavBarPrefill()
            }
        }
    }

    /// NavButtonComponent: the pre-filled items are the component's now
    func takeNavBarPrefill() -> NavBarItems? {
        defer { navBarPrefill = nil }
        return navBarPrefill
    }

    /// An error screen, or no `connect` in time: the pre-filled buttons go
    func dropNavBarPrefill() {
        navBarPrefill?.remove(from: navigationItem)
        navBarPrefill = nil
    }

    /// The error screen is shown: it has its own beacon, the watchdog has nothing to add (StuckScreen.swift)
    func visitFailed() {
        stuckWatch.finish()
    }

    // Our loading logo instead of Hotwire's grey spinner (LoadingState)
    override func showVisitableActivityIndicator() {
        loading.loadingStarted()
        pageLook.loadStarted()
        visitStage = .started
        // Back, a reload: waiting for its page again, like the first time
        stuckWatch.loadStarted()
        CrashReporting.visit("started", url: currentVisitableURL)
        // Hotwire calls this when a visit of this page starts (a reload, pull to refresh and Try again too), never for a
        // tab merely shown: a load in front makes the tab the player's again (TabStartOver.visitStarted)
        TabStartOver.visitStarted?(self)
    }

    override func hideVisitableActivityIndicator() {
        loading.loadingEnded()
        super.hideVisitableActivityIndicator()
    }

    /// In front for the stuck-screen watchdog: in the window, the top of its stack, and that stack is the one shown - a
    /// tab's stack with nothing presented over the tab bar, or the presented stack on top (StuckScreen.swift)
    var isInFront: Bool {
        guard isViewLoaded, view.window != nil, let stack = navigationController, stack.topViewController === self,
              var top = view.window?.rootViewController else { return false }
        while let presented = top.presentedViewController, !presented.isBeingDismissed {
            top = presented
        }
        if top === stack {
            return true
        }
        // Nothing is presented: the window's root holds the tab bar controller (RootController)
        guard let tabBar = stack.tabBarController, tabBar === top || tabBar.parent === top else { return false }
        return stack.presentingViewController == nil && tabBar.selectedViewController === stack
    }

    private func reportStuck(waited: TimeInterval) {
        let path = DiagnosticsScrubber.pathTemplate(of: currentVisitableURL)
        let stage = visitStage
        let presented = isPresentedStack
        guard let webView = visitableView.webView else {
            CrashReporting.reportStuckScreen(path: path, stage: stage, waited: waited, webViewAttached: false, webViewPath: nil, readyState: "no web view", presented: presented)
            return
        }
        let webViewPath = webView.url.map(DiagnosticsScrubber.pathTemplate(of:))
        // The page's own state, if its process answers within a second - a hung page may not
        var sent = false
        let send: (String) -> Void = { readyState in
            guard !sent else { return }
            sent = true
            CrashReporting.reportStuckScreen(path: path, stage: stage, waited: waited, webViewAttached: true, webViewPath: webViewPath, readyState: readyState, presented: presented)
        }
        webView.evaluateJavaScript("document.readyState") { result, _ in
            send((result as? String).flatMap { ["loading", "interactive", "complete"].contains($0) ? $0 : nil } ?? "unknown")
        }
        DispatchQueue.main.asyncAfter(deadline: .now() + 1) { send("no answer") }
    }

    /// Any screen of a presented stack (a sheet, a modal)
    private var isPresentedStack: Bool {
        presentingViewController != nil || navigationController?.presentingViewController != nil
    }

    /// The first screen of a presented stack (the menu sheet, the sign-in sheet)
    private var isSheetRoot: Bool {
        (presentingViewController != nil || navigationController?.presentingViewController != nil)
            && (navigationController?.viewControllers.first === self || navigationController == nil)
    }
}

/// A sheet pulled down while its page is held (LeaveGuardComponent)
extension MspWebViewController: UIAdaptivePresentationControllerDelegate {
    func presentationControllerDidAttemptToDismiss(_ presentationController: UIPresentationController) {
        // Not a full-screen page that never closes by a pull, nor one with another screen above it
        guard couldBePulledDown, navigationController?.topViewController === self else { return }
        asksBeforeClose?()
    }
}
