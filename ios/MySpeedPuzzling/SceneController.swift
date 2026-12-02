import HotwireNative
import UIKit

final class SceneController: UIResponder {
    var window: UIWindow?

    private lazy var tabBarController = MspTabBarController(
        navigatorDelegate: self,
        lazyLoadTabs: true
    )
}

extension SceneController: UIWindowSceneDelegate {
    func scene(_ scene: UIScene, willConnectTo session: UISceneSession, options connectionOptions: UIScene.ConnectionOptions) {
        guard let windowScene = scene as? UIWindowScene else { return }

        window = UIWindow(windowScene: windowScene)
        window?.rootViewController = tabBarController
        window?.makeKeyAndVisible()

        tabBarController.load(HotwireTab.all)
        // A tapped push (PushNotifications) - also one that launched the app, opened now that the tabs exist
        PushNotifications.shared.tabBarController = tabBarController

        // Localized alert buttons, no second camera prompt on our own site (UIController)
        for tab in HotwireTab.all {
            if let navigator = tabBarController.navigator(for: tab) {
                navigator.webkitUIDelegate = UIController(delegate: navigator)
            }
        }

        AuthStateComponent.onChange = { [weak self] signedIn in
            self?.startOtherTabsOver(signedOut: !signedIn)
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

    /// After a sign-in or sign-out every tab except the one in front starts over from its start URL (the server
    /// redirects it to the right page for the new state). Tabs never opened have nothing to reset.
    private func startOtherTabsOver(signedOut: Bool = false) {
        let active = tabBarController.activeNavigator
        let home = HotwireTab.all.first { $0.url.lastPathComponent == "home" }

        for tab in HotwireTab.all {
            guard let navigator = tabBarController.navigator(for: tab), navigator !== active else { continue }
            startOver(tab, navigator)
        }

        // Signed out somewhere else than Home (the menu sheet is on every tab): the welcome page belongs to Home - go
        // there, and the tab that showed it starts over too
        if signedOut, let home, let homeNavigator = tabBarController.navigator(for: home), active !== homeNavigator,
           let activeTab = HotwireTab.all.first(where: { tabBarController.navigator(for: $0) === active }) {
            tabBarController.selectTab(named: "home")
            startOver(activeTab, active)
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
        .accept
    }

    /// Our own error screen (ErrorScreen, via Hotwire.config.makeCustomErrorView) - and a line on the server about it
    func visitableDidFailRequest(_ visitable: Visitable, error: HotwireNativeError, retryHandler: RetryBlock?) {
        VisitErrorBeacon.send(url: visitable.initialVisitableURL, error: error)

        if let errorPresenter = visitable as? ErrorPresenter {
            errorPresenter.presentError(error, retryHandler: retryHandler)
        }
    }
}
