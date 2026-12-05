import HotwireNative
import UIKit

/// After a sign-in, sign-out or account switch (AuthStateComponent): which pages speak and which tabs start over
/// (docs/features/mobile-apps/native-chrome.md WP14, #594) - the pure rules, unit-tested (TabStartOverTests), as
/// Android's `AuthStateTracker.counts` and `TabStartOver.plan`.
enum TabStartOver {
    /// Whether a page's report counts (auth state, the Profile tab's picture, the badge counts): its tab is in front, or
    /// the app did not start that tab's current load while it was hidden. A page the app loaded in a hidden tab by
    /// itself (TabPreload, a tab starting over - until a visit starts there in front) may have been requested before a
    /// sign-in or sign-out finished; its late report would flip the state back, start every tab over again and reset
    /// the Profile tab's picture. Every other page counts wherever it connects: signed in or out, then a quick tap on
    /// another tab before the page after it reported. A sheet belongs to the tab that presents it.
    static func counts(inFront: Bool, appLoadedHidden: Bool) -> Bool {
        inFront || !appLoadedHidden
    }

    /// Every tab except the one whose page **reported** starts over - the tab in front included. Not "except the one in
    /// front": signed in, out or as someone else on tab A, then a quick tap on tab B before A's page reported, B is in
    /// front and still shows the old account's (or a guest's) page, while A already shows the new state. A sign-out's
    /// landing at Home is the `replace_root` proposal's (SceneController.handle), not this rule's.
    static func tabsToStartOver(all: [String], reporter: String) -> [String] {
        all.filter { $0 != reporter }
    }

    /// The tab a page belongs to: its own stack, or the sheet stack of that tab's navigator
    @MainActor static func tab(of viewController: UIViewController, in controller: HotwireTabBarController) -> HotwireTab? {
        guard let stack = viewController.navigationController else { return nil }
        return HotwireTab.all.first { tab in
            guard let navigator = controller.navigator(for: tab) else { return false }
            return stack === navigator.rootViewController || stack === navigator.modalRootViewController
        }
    }

    /// Set by SceneController: the tab of a reporting page when its report counts, else nil (or a detached page)
    @MainActor static var reportingTab: ((UIViewController) -> HotwireTab?)?

    /// Whether a page's report counts, for the components that only need a yes (no SceneController: counts)
    @MainActor static func reportCounts(_ viewController: UIViewController?) -> Bool {
        guard let resolve = reportingTab else { return true }
        guard let viewController else { return false }
        return resolve(viewController) != nil
    }
}

extension HotwireTab {
    /// The tab's name, the last part of its start URL (`/native/tab/<name>`)
    var name: String { url.lastPathComponent }
}
