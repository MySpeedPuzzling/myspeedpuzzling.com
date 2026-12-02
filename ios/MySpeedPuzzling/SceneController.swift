import HotwireNative
import UIKit

final class SceneController: UIResponder {
    var window: UIWindow?

    private lazy var tabBarController = HotwireTabBarController(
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

        // Launched by a link or a quick action (IncomingLinks.swift)
        connectionOptions.userActivities.forEach { open(userActivity: $0) }
        if let shortcutItem = connectionOptions.shortcutItem {
            open(shortcutItem: shortcutItem)
        }
    }

    func scene(_ scene: UIScene, continue userActivity: NSUserActivity) {
        open(userActivity: userActivity)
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
}

extension SceneController: NavigatorDelegate {
    func handle(proposal: VisitProposal, from navigator: Navigator) -> ProposalResult {
        .accept
    }
}
