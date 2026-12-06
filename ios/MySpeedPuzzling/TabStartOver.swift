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

    /// How long a sign-out's load of Home counts as "Home is getting its guest page" (below)
    static let signOutHomeWindow: TimeInterval = 5

    /// A sign-out on another tab than Home loads Home twice otherwise: its `replace_root` landing routes the welcome page
    /// into Home (SceneController.handle) and its auth-state report starts every tab but the reporter over - Home too,
    /// to its start URL, which gives a guest the same welcome page. Whichever of the two comes second leaves Home alone
    /// when the other one went there within the last few seconds (`since`). The landing's proposal comes with the
    /// response, the report after the page has drawn - so it is normally the report that skips Home. No landing (a
    /// session that ended elsewhere): the report starts Home over, as before.
    static func homeAlreadyLoadsGuestPage(since: Date?, now: Date) -> Bool {
        guard let since else { return false }
        let age = now.timeIntervalSince(since)
        return age >= 0 && age < signOutHomeWindow
    }

    /// The two loads of Home a sign-out on another tab asks for (`homeAlreadyLoadsGuestPage`), each recorded when it
    /// really goes to Home - never ahead: a landing that never ran (its transition could not queue it) must not keep the
    /// report from starting Home over, or Home keeps the signed-in page (review of #626)
    struct SignOutHome {
        private var landingAt: Date?
        private var reportAt: Date?

        /// The landing is about to route the welcome page into Home: false when the report did it within the window
        mutating func landingRoutesHome(now: Date) -> Bool {
            guard !TabStartOver.homeAlreadyLoadsGuestPage(since: reportAt, now: now) else { return false }
            landingAt = now
            return true
        }

        /// The sign-out report is about to start Home over: false when the landing did it within the window
        mutating func reportRestartsHome(now: Date) -> Bool {
            guard !TabStartOver.homeAlreadyLoadsGuestPage(since: landingAt, now: now) else { return false }
            reportAt = now
            return true
        }
    }

    /// After an account switch (the e-mailed sign-in link of another address, AuthStateComponent `.account`): which
    /// screens of the reporting page's stack stay, by index - the tab's first screen (its URL is the tab's own, account-
    /// free page, loaded again from the network on Back) and the reporting page with what is above it. The pages between
    /// were the previous account's: Back reached them.
    static func keptAfterAccountSwitch(count: Int, reporterAt: Int) -> [Int] {
        guard reporterAt > 0, reporterAt < count else { return Array(0..<count) }
        return [0] + Array(reporterAt..<count)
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

    /// Set by SceneController: a visit of this page starts (MspWebViewController.showVisitableActivityIndicator - every
    /// visit that loads: a tap, a reload, pull to refresh, the error screen's Try again; not a restore from a copy, not a
    /// tab merely shown). Its tab in front: the mark of a hidden load goes - the player started this load
    @MainActor static var visitStarted: ((UIViewController) -> Void)?

    /// Whether a visit starting on a page ends its tab's hidden-load mark: only a visit the player sees start (#594 -
    /// a hidden tab's own loads keep it)
    static func visitClearsMark(inFront: Bool) -> Bool {
        inFront
    }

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
