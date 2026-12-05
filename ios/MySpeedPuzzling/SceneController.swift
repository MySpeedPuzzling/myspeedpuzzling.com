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
    /// A sign-in/out was reported while a sheet was up: the other tabs start over once it is gone
    private var startOverPending = false
}

extension SceneController: UIWindowSceneDelegate {
    func scene(_ scene: UIScene, willConnectTo session: UISceneSession, options connectionOptions: UIScene.ConnectionOptions) {
        guard let windowScene = scene as? UIWindowScene else { return }

        window = UIWindow(windowScene: windowScene)
        window?.rootViewController = tabBarController
        window?.makeKeyAndVisible()
        if let window {
            launchCover.show(in: window)
        }
        // The first page drawn (whichever tab - a link or a push may have chosen it): the cover goes, the other tabs
        // load in the background (TabPreload)
        renderObserver = NotificationCenter.default.addObserver(forName: MspWebViewController.didRender, object: nil, queue: .main) { [weak self] _ in
            MainActor.assumeIsolated { self?.firstPageDidRender() }
        }

        tabBarController.load(HotwireTab.all)
        // A tapped push (PushNotifications) - also one that launched the app, opened now that the tabs exist
        PushNotifications.shared.tabBarController = tabBarController

        // Localized alert buttons, no second camera prompt on our own site (UIController)
        for tab in HotwireTab.all {
            if let navigator = tabBarController.navigator(for: tab) {
                navigator.webkitUIDelegate = UIController(delegate: navigator)
            }
        }

        AuthStateComponent.onChange = { [weak self] _ in
            // Sign in vs Messages and Bell: no new screen starts with the old state's buttons (NavBarPrefill)
            NavBarPrefill.forget()
            self?.startOtherTabsOver()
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
        // Launched by a tap on the home-screen widget (WidgetLink.swift)
        WidgetLink.open(connectionOptions.urlContexts, in: tabBarController)
    }

    func scene(_ scene: UIScene, continue userActivity: NSUserActivity) {
        open(userActivity: userActivity)
    }

    /// A tap on the home-screen widget while the app runs (WidgetLink.swift)
    func scene(_ scene: UIScene, openURLContexts URLContexts: Set<UIOpenURLContext>) {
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
        TabPreload.start(in: tabBarController)
    }

    /// After a sign-in or sign-out every tab except the one in front starts over from its start URL (the server
    /// redirects it to the right page for the new state). Tabs never opened have nothing to reset.
    private func startOtherTabsOver() {
        // A sheet is up (the sign-in sheet going on to "Set a fresh password?"): a restart is Hotwire's `replace_root`,
        // whose `dismiss` on a tab's navigation controller reaches the sheet the tab bar presents and closes it. The
        // restart waits until the sheet is gone - with the tabs loading in the background (TabPreload) the other tabs
        // always have a page to restart
        guard tabBarController.presentedViewController == nil else {
            guard !startOverPending else { return }
            startOverPending = true
            Task { @MainActor [weak self] in
                while let self, self.tabBarController.presentedViewController != nil {
                    try? await Task.sleep(nanoseconds: 300_000_000)
                }
                self?.startOverPending = false
                self?.startOtherTabsOver()
            }
            return
        }

        let active = tabBarController.activeNavigator

        for tab in HotwireTab.all {
            guard let navigator = tabBarController.navigator(for: tab), navigator !== active else { continue }
            startOver(tab, navigator)
        }
    }

    private func startOver(_ tab: HotwireTab, _ navigator: Navigator) {
        guard !navigator.rootViewController.viewControllers.isEmpty else { return }

        navigator.route(VisitProposal(
            url: tab.url,
            options: VisitOptions(action: .replace),
            properties: ["context": "default", "presentation": "replace_root", "animated": false]
        ))
    }
}

extension SceneController: NavigatorDelegate {
    func handle(proposal: VisitProposal, from navigator: Navigator) -> ProposalResult {
        // A redirect during a push (a page from the menu sheet) waits until the stack stands still (RedirectAfterTransition)
        if RedirectAfterTransition.deferIfMoving(proposal, on: navigator) {
            return .reject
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
                homeNavigator.route(proposal)
                // The tab signed out from showed the welcome page too (Turbo renders the redirect): it starts over
                if let tab = HotwireTab.all.first(where: { self.tabBarController.navigator(for: $0) === navigator }) {
                    startOver(tab, navigator)
                }
            }

            DispatchQueue.main.async {
                if let transition = navigator.rootViewController.transitionCoordinator {
                    transition.animate(alongsideTransition: nil) { _ in DispatchQueue.main.async(execute: landAtHome) }
                } else {
                    landAtHome()
                }
            }

            return .reject
        }

        return .accept
    }

    /// Our own error screen (ErrorScreen, via Hotwire.config.makeCustomErrorView) - and a line on the server about it
    func visitableDidFailRequest(_ visitable: Visitable, error: HotwireNativeError, retryHandler: RetryBlock?) {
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
        }
    }
}
