import HotwireNative
import UIKit

final class SceneController: UIResponder {
    var window: UIWindow?

    private lazy var tabBarController = MspTabBarController(
        navigatorDelegate: self,
        lazyLoadTabs: true
    )

    /// The launch screen until the first page has drawn (LaunchCover.swift)
    private let launchCover = LaunchCover()
    private var renderObserver: NSObjectProtocol?
    /// A sign-in/out was reported while a sheet was up: the other tabs start over once it is gone (the tab that reported)
    private var startOverPending = false
    private var pendingReporter: HotwireTab?
    private var pendingSignedIn = true
    /// A sign-out's landing at Home (`replace_root`, handle) and a sign-out report's start-over of Home load the same
    /// guest page there - whichever comes second leaves Home alone (TabStartOver.SignOutHome)
    private var signOutHome = TabStartOver.SignOutHome()
    /// Tabs whose current load the app started while they were hidden - TabPreload, a start-over (TabStartOver.counts)
    private var loadedHidden = Set<String>()
    /// "No connection" tries again by itself once the phone is online (ConnectionReturn.swift)
    private let connectionWatch = ConnectionWatch()
    private let failedPages = FailedPages()
    private var renderedObserver: NSObjectProtocol?
    private var lookObserver: NSObjectProtocol?
    /// The menu under the card; nil in a build without it
    private var sideMenu: SideMenu?
}

extension SceneController: UIWindowSceneDelegate {
    func scene(_ scene: UIScene, willConnectTo session: UISceneSession, options connectionOptions: UIScene.ConnectionOptions) {
        guard let windowScene = scene as? UIWindowScene else { return }

        window = UIWindow(windowScene: windowScene)
        let root = RootController(content: tabBarController)
        window?.rootViewController = root
        window?.makeKeyAndVisible()
        if let window {
            // First: the cover already wears the look
            // Asked before the tabs exist too: Hotwire's `activeNavigator` ends the app then
            Appearance.shared.start(in: window) { [weak self] in
                (self?.tabBarController.selectedViewController as? UINavigationController)?.topViewController
            }
            launchCover.show(in: window)
        }
        // The first page drawn (whichever tab - a link or a push may have chosen it): the cover goes, the other tabs
        // load in the background (TabPreload)
        renderObserver = NotificationCenter.default.addObserver(forName: MspWebViewController.didRender, object: nil, queue: .main) { [weak self] _ in
            MainActor.assumeIsolated { self?.firstPageDidRender() }
        }

        lookObserver = NotificationCenter.default.addObserver(forName: Appearance.barsDidChange, object: nil, queue: .main) { [weak self] _ in
            MainActor.assumeIsolated { self?.tabBarController.refreshImages() }
        }

        tabBarController.load(HotwireTab.all)
        if Environment.sideMenuEnabled {
            let menu = SideMenu(root: root, tabs: tabBarController)
            sideMenu = menu
            SideMenu.shared = menu
        }
        QuickActions.publish()
        AppLanguageComponent.changed = { [weak self] in
            self?.tabBarController.refreshTitles()
            QuickActions.publish()
            self?.sideMenu?.languageChanged()
        }
        // A tapped push (PushNotifications) - also one that launched the app, opened now that the tabs exist
        PushNotifications.shared.tabBarController = tabBarController
        RevealedPage.tabBarController = tabBarController
        PurchaseIntentRouter.shared.tabBarController = tabBarController
        LiveCardTaps.shared.tabBarController = tabBarController

        // Back online: the page in front tries again by itself; a tab shown again (or the app back in front) while the
        // phone is online: so does its page if it shows "No connection" (ConnectionReturn)
        renderedObserver = NotificationCenter.default.addObserver(forName: MspWebViewController.didRender, object: nil, queue: .main) { [weak self] note in
            MainActor.assumeIsolated {
                if let page = note.object as? UIViewController { self?.failedPages.rendered(page) }
            }
        }
        // Only while the app is in front: the path monitor runs for the app's lifetime (the foreground has its own try)
        connectionWatch.onBack = { [weak self] in
            guard let self, self.window?.windowScene?.activationState == .foregroundActive else { return }
            self.retryPageInFront(online: true)
        }
        connectionWatch.start()
        // The error screen found the server answering again (LoadReason.swift)
        LoadAutoRetry.isInFront = { [weak self] url in (self?.pageInFront as? Visitable)?.currentVisitableURL == url }
        LoadAutoRetry.retryInFront = { [weak self] _ in self?.retryPageInFront(online: true) ?? false }
        tabBarController.onTabShown = { [weak self] in
            Appearance.shared.barsFollow()
            self?.sideMenu?.close()
            self?.retryPageInFront()
        }

        // Localized alert buttons, no second camera prompt on our own site (UIController)
        for tab in HotwireTab.all {
            if let navigator = tabBarController.navigator(for: tab) {
                navigator.webkitUIDelegate = UIController(delegate: navigator)
            }
        }

        // A report counts when its tab is in front or the app did not load that tab hidden by itself (#594)
        // A page that keeps ending its process (EndedPageLoop)
        MspWebViewController.showError = { [weak self] page, error, retry in
            self?.visitableDidFailRequest(page, error: error, retryHandler: retry)
        }
        TabStartOver.reportingTab = { [weak self] page in
            guard let self, let tab = TabStartOver.tab(of: page, in: tabBarController) else { return nil }
            let inFront = tabBarController.navigator(for: tab) === tabBarController.activeNavigator
            return TabStartOver.counts(inFront: inFront, appLoadedHidden: loadedHidden.contains(tab.name)) ? tab : nil
        }
        // Any load the player sees start - a tap, pull to refresh, the error screen's Try again, a reload - makes the tab
        // the player's again, not only a proposal routed there (handle(proposal:from:))
        TabStartOver.visitStarted = { [weak self] page in
            guard let self, let tab = TabStartOver.tab(of: page, in: tabBarController) else { return }
            let inFront = tabBarController.navigator(for: tab) === tabBarController.activeNavigator
            if TabStartOver.visitClearsMark(inFront: inFront) {
                loadedHidden.remove(tab.name)
            }
        }
        AuthStateComponent.onChange = { [weak self] signedIn, reporter in
            // Sign in vs Messages and Bell: no new screen starts with the old state's buttons (NavBarPrefill)
            NavBarPrefill.forget()
            self?.sideMenu?.contentsChanged()
            self?.startOtherTabsOver(reporter: reporter, signedIn: signedIn)
        }
        AuthStateComponent.onAccountSwitch = { [weak self] page in
            self?.dropPreviousAccountPages(below: page)
        }
        ProfileTabAvatar.forget()
        AuthStateComponent.onAvatar = { [weak self] signedIn, avatar, initials in
            // A server without the top bar sends no picture data: leave the icon alone
            guard let self, !signedIn || initials != nil else { return }
            ProfileTabAvatar.apply(signedIn: signedIn, avatarURL: avatar, initials: initials, to: self.tabBarController)
        }

        // Launched by a link or a quick action (IncomingLinks.swift)
        connectionOptions.userActivities.forEach { open(userActivity: $0) }
        if let shortcutItem = connectionOptions.shortcutItem {
            open(shortcutItem: shortcutItem)
        }
        // Launched by a tap on the lock screen card (LiveCardTaps.swift) or on the home-screen widget (WidgetLink.swift)
        if !LiveCardTaps.shared.open(connectionOptions.urlContexts) {
            WidgetLink.open(connectionOptions.urlContexts, in: tabBarController)
        }
#if MSP_STORE_SHOTS
        StoreShots.start(in: tabBarController)
#endif
    }

    func sceneWillEnterForeground(_ scene: UIScene) {
        retryPageInFront()
        LiveCards.shared.sweep()
    }

    /// A start noted by voice or a button while the app was away or not running
    func sceneDidBecomeActive(_ scene: UIScene) {
        LiveCardTaps.shared.openNotedStart()
    }

    /// Leaving the app right after saving a time: the My puzzling widget counts it at once, not in half an hour
    func sceneDidEnterBackground(_ scene: UIScene) {
        PersonalWidget.reload()
    }

    /// The top page of the sheet, or of the tab when nothing is presented
    private var pageInFront: UIViewController? {
        let navigator = tabBarController.activeNavigator
        let stack = tabBarController.presentedViewController != nil ? navigator.modalRootViewController : navigator.rootViewController
        return stack.topViewController
    }

    /// The page in front (a sheet's included) tries again when it shows "No connection" (or "too slow") and the phone
    /// is online - never a hidden tab's page: that one waits until it is shown (ConnectionReturn)
    @discardableResult
    private func retryPageInFront(online: Bool? = nil) -> Bool {
        let retried = failedPages.retry(pageInFront, online: online ?? connectionWatch.isOnline)
#if DEBUG
        if retried {
            debugPrint("[MspConnection] the page in front tries again (online)")
        }
#endif
        return retried
    }

    func scene(_ scene: UIScene, continue userActivity: NSUserActivity) {
        open(userActivity: userActivity)
    }

    /// A tap on the lock screen card or the home-screen widget while the app runs
    func scene(_ scene: UIScene, openURLContexts URLContexts: Set<UIOpenURLContext>) {
        if LiveCardTaps.shared.open(URLContexts) { return }
        WidgetLink.open(URLContexts, in: tabBarController)
    }

    func windowScene(_ windowScene: UIWindowScene, performActionFor shortcutItem: UIApplicationShortcutItem, completionHandler: @escaping (Bool) -> Void) {
        completionHandler(open(shortcutItem: shortcutItem))
    }

    private func open(userActivity: NSUserActivity) {
        guard userActivity.activityType == NSUserActivityTypeBrowsingWeb, let link = userActivity.webpageURL else { return }

        guard let url = IncomingLinks.appURL(for: link, linkHost: IncomingLinks.linkHost, baseURL: Environment.baseURL),
              tabBarController.openIncoming(url) else {
            // Not a link the app routes: the browser shows it
            UIApplication.shared.open(link)
            return
        }
    }

    @discardableResult
    private func open(shortcutItem: UIApplicationShortcutItem) -> Bool {
        guard let url = IncomingLinks.shortcutURL(type: shortcutItem.type, baseURL: Environment.baseURL) else { return false }

        return tabBarController.openIncoming(url)
    }

    private func firstPageDidRender() {
        if let renderObserver {
            NotificationCenter.default.removeObserver(renderObserver)
        }
        renderObserver = nil
        launchCover.dismiss()
        TabPreload.start(in: tabBarController) { [weak self] tab in self?.loadedHidden.insert(tab.name) }
    }

    /// After a sign-in or sign-out every tab except the one whose page reported starts over from its start URL (the
    /// server redirects it to the right page for the new state) - the tab in front too: the player may have switched
    /// tabs before the report arrived, and that tab still shows the old state (TabStartOver.tabsToStartOver). Tabs never
    /// opened have nothing to reset. `reporter` nil (no tab known): every tab but the one in front, as before.
    private func startOtherTabsOver(reporter: HotwireTab?, signedIn: Bool) {
        // A sheet is up (the sign-in sheet going on to "Set a fresh password?"): a restart is Hotwire's `replace_root`,
        // whose `dismiss` on a tab's navigation controller reaches the sheet the tab bar presents and closes it. The
        // restart waits until the sheet is gone - with the tabs loading in the background (TabPreload) the other tabs
        // always have a page to restart
        guard tabBarController.presentedViewController == nil else {
            // The tab that reported, not the one in front once the sheet is gone (the player may switch meanwhile)
            pendingReporter = reporter
            pendingSignedIn = signedIn
            guard !startOverPending else { return }
            startOverPending = true
            Task { @MainActor [weak self] in
                while let self, self.tabBarController.presentedViewController != nil {
                    try? await Task.sleep(nanoseconds: 300_000_000)
                }
                guard let self else { return }
                startOverPending = false
                let reporter = pendingReporter
                pendingReporter = nil
                startOtherTabsOver(reporter: reporter, signedIn: pendingSignedIn)
            }
            return
        }

        let keep = reporter?.name ?? HotwireTab.all.first { tabBarController.navigator(for: $0) === tabBarController.activeNavigator }?.name
        let names = keep.map { TabStartOver.tabsToStartOver(all: HotwireTab.all.map(\.name), reporter: $0) } ?? HotwireTab.all.map(\.name)

        for tab in HotwireTab.all where names.contains(tab.name) {
            guard let navigator = tabBarController.navigator(for: tab) else { continue }
            if !signedIn, tab.name == Self.home {
                // Signed out on another tab: its landing loaded the welcome page into Home already (handle) - once
                guard signOutHome.reportRestartsHome(now: Date()) else { continue }
            }
            startOver(tab, navigator)
        }
    }

    private static let home = "home"

    /// Signed in as another account by the e-mailed link (AuthStateComponent `.account`): the other tabs start over, and
    /// the reporting page's own tab keeps only its first screen (the tab's account-free page, loaded again on Back) and
    /// the reporting page with what is above it (TabStartOver.keptAfterAccountSwitch) - Back reached the previous
    /// account's pages (its profile, settings). Only a tab's own stack, not a sheet; after a running push or pop.
    private func dropPreviousAccountPages(below page: UIViewController) {
        guard let stack = page.navigationController,
              let tab = HotwireTab.all.first(where: { tab in
                  guard let navigator = tabBarController.navigator(for: tab) else { return false }
                  return navigator.rootViewController === stack || navigator.modalRootViewController === stack
              }),
              let navigator = tabBarController.navigator(for: tab) else { return }

        // Reported from a sheet (a legacy account's "Set a fresh password?" after the link): the tab's own stack under
        // it holds the previous account's pages - dropped once the sheet is gone (the page under it is reloaded as the
        // new account by then), the top of that stack standing for the reporter
        guard stack === navigator.rootViewController else {
            Task { @MainActor [weak self] in
                while let self, self.tabBarController.presentedViewController != nil {
                    try? await Task.sleep(nanoseconds: 300_000_000)
                }
                guard let self, let top = navigator.rootViewController.topViewController else { return }
                dropPreviousAccountPages(below: top)
            }
            return
        }

        afterTransition(of: stack) { [weak stack, weak page] in
            guard let stack, let page, let index = stack.viewControllers.firstIndex(of: page) else { return }
            let controllers = stack.viewControllers
            let kept = TabStartOver.keptAfterAccountSwitch(count: controllers.count, reporterAt: index).map { controllers[$0] }
            guard kept.count < controllers.count else { return }
            stack.setViewControllers(kept, animated: false)
        }
    }

    /// Runs `work` once a push, pop or dismissal running on `root` (or on what it presents) has ended - on the next turn
    /// when nothing moves, or when the coordinator cannot queue it (its completion would never run then)
    private func afterTransition(of root: UIViewController, _ work: @escaping () -> Void) {
        guard let transition = root.transitionCoordinator ?? root.presentedViewController?.transitionCoordinator else {
            DispatchQueue.main.async(execute: work)
            return
        }
        let queued = transition.animate(alongsideTransition: nil) { _ in DispatchQueue.main.async(execute: work) }
        if !queued {
            DispatchQueue.main.async(execute: work)
        }
    }

    /// The tab's start URL as a fresh root (`replace_root`). Hidden: its page's reports do not count until a visit
    /// starts there in front (TabStartOver.counts); in front (the player switched tabs before the report) it loads where
    /// the player looks, and counts.
    private func startOver(_ tab: HotwireTab, _ navigator: Navigator) {
        guard !navigator.rootViewController.viewControllers.isEmpty else { return }
        CrashReporting.breadcrumb("tab", "tab started over \(tab.url.lastPathComponent)")

        let proposal = VisitProposal(
            url: tab.url,
            options: VisitOptions(action: .replace),
            properties: ["context": "default", "presentation": "replace_root", "animated": false]
        )

        guard navigator === tabBarController.activeNavigator else {
            loadedHidden.insert(tab.name)
            navigator.route(proposal)
            return
        }
        loadedHidden.remove(tab.name)

        // In front a push or pop may be running (the player tapped a link right after the tab): a root swap during it
        // can leave the new root out of the window (native-chrome.md "QA fixes") - wait for it, as
        // landAtHome does
        let root = navigator.rootViewController
        guard let transition = root.transitionCoordinator ?? root.presentedViewController?.transitionCoordinator else {
            navigator.route(proposal)
            return
        }
        let queued = transition.animate(alongsideTransition: nil) { _ in
            DispatchQueue.main.async { navigator.route(proposal) }
        }
        // Not queued (nothing animates): the completion never runs - route on the next turn
        if !queued {
            DispatchQueue.main.async { navigator.route(proposal) }
        }
    }
}

extension SceneController: NavigatorDelegate {
    func handle(proposal: VisitProposal, from navigator: Navigator) -> ProposalResult {
        // The trail of a crash or stuck-screen report: path template only (CrashReporting)
        CrashReporting.visit("proposed", url: proposal.url, data: ["context": "\(proposal.context)", "presentation": "\(proposal.presentation)"])

        // A redirect during a push (a page from the menu sheet) waits until the stack stands still (RedirectAfterTransition)
        if RedirectAfterTransition.deferIfMoving(proposal, on: navigator) {
            return .reject
        }

        // A visit starts in front (a page, a sheet): the tab is the player's again - its reports count (TabStartOver)
        if navigator === tabBarController.activeNavigator,
           let tab = HotwireTab.all.first(where: { tabBarController.navigator(for: $0) === navigator }) {
            loadedHidden.remove(tab.name)
            // A push, a link, a quick action: the card goes back over what opens
            sideMenu?.close()
        }

        // Signing out lands on the welcome page as a fresh root (`replace_root`, NativeSignOutSubscriber): that is Home's
        // place, not the tab where the menu sheet was opened (that tab kept the welcome page as its root). The redirect
        // is proposed once the sign-out answered (cookies gone), so Home's pages load signed out; switching tabs earlier
        // let Home's own requests race the sign-out and the remember-me cookie signed the player in again. The other
        // tabs start over once a page reports the signed-out state (AuthStateComponent). The tab switch waits
        // for the running push/dismiss transition. Our own tab restarts (startOver) never get here: tab start URLs
        if proposal.properties["presentation"] as? String == "replace_root",
           !HotwireTab.all.contains(where: { $0.url == proposal.url }),
           let home = HotwireTab.all.first(where: { $0.url.lastPathComponent == "home" }),
           let homeNavigator = tabBarController.navigator(for: home), navigator !== homeNavigator {
            let landAtHome = { [weak self] in
                guard let self else { return }
                tabBarController.selectTab(named: "home")
                // The report came first and already started Home over to the same welcome page: once is enough
                if signOutHome.landingRoutesHome(now: Date()) {
                    homeNavigator.route(proposal)
                }
                // The tab signed out from showed the welcome page too (Turbo renders the redirect): it starts over
                if let tab = HotwireTab.all.first(where: { self.tabBarController.navigator(for: $0) === navigator }) {
                    startOver(tab, navigator)
                }
            }

            // After a running push/dismiss - also when its coordinator cannot queue the work (the completion would never
            // run: no landing, and a report then leaving Home to it kept the signed-in page)
            DispatchQueue.main.async { [weak self] in
                self?.afterTransition(of: navigator.rootViewController, landAtHome)
            }

            return .reject
        }

        // The native search screen (docs/features/site-search.md): the search page under a native field
        if proposal.viewController == SearchScreen.viewControllerName {
            return .acceptCustom(SearchScreen(url: proposal.url))
        }

        return .accept
    }

    /// A visit's request finished (Hotwire calls this for the page that owns the web view) - a breadcrumb (CrashReporting)
    func requestDidFinish(at url: URL) {
        CrashReporting.visit("completed", url: url)
    }

    /// Our own error screen (ErrorScreen, via Hotwire.config.makeCustomErrorView) - and a line on the server about it
    func visitableDidFailRequest(_ visitable: Visitable, error: HotwireNativeError, retryHandler: RetryBlock?) {
        CrashReporting.visit("failed", url: visitable.initialVisitableURL, data: ["error": ErrorKind(error).rawValue, "status": error.statusCode ?? 0])
        // An error screen is not a stuck screen: it has the beacon below (StuckScreen.swift)
        (visitable as? MspWebViewController)?.visitFailed()

        // One error screen per page without Turbo: Hotwire reports it twice (not ready, then not present), and its own
        // 30 s timer reports it again after TurboLessPage did - the screen already shown stays (its Try again still
        // retries the visit). Any other failure replaces the screen shown
        if error.isTurboMissing, let presenter = visitable as? UIViewController, ErrorScreen.isShown(on: presenter) {
            return
        }
        VisitErrorBeacon.send(url: visitable.initialVisitableURL, error: error)
        // The error screen is the first thing to see: no launch screen over it (and no background tab loads)
        launchCover.dismiss(after: 0)

        // The error screen has no page to answer the top bar's buttons
        (visitable as? MspWebViewController)?.dropNavBarPrefill()

        if let errorPresenter = visitable as? ErrorPresenter {
            // A new failure replaces the screen shown, never stacks over it
            errorPresenter.removeErrorViewController()
            // The factory (AppDelegate) gets only the error; the blocked check needs the page
            ErrorScreen.pendingPageURL = visitable.currentVisitableURL
            errorPresenter.presentError(error, retryHandler: retryHandler)
            ErrorScreen.pendingPageURL = nil
            // What its "Try again" does, for a try by itself once the phone is online (ConnectionReturn)
            if let retryHandler {
                failedPages.failed(errorPresenter, kind: ErrorKind(error)) { [weak errorPresenter] in
                    retryHandler()
                    errorPresenter?.removeErrorViewController()
                }
            }
        }
    }
}
