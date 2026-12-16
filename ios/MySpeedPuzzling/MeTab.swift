import HotwireNative
import UIKit
import WebKit

/// A tap on Me from another tab always shows the Me menu (docs/features/mobile-apps/native-chrome.md "Me always opens the
/// menu", Jan 2026-12-16; Android's twin MeTab.kt). Every other tab keeps its place, as iOS tabs do.
///
/// The pages over the menu go while the tab is still hidden, before it is shown: no old page for a moment, no slide. Not
/// over work that is not saved: the page in front is asked as the player leaves the tab (assets/native_unsaved_work.js) - at
/// the tap there is no time for a page's answer. A link, a push or a widget that opens a page in Me selects the tab
/// itself and never comes here.
@MainActor
enum MeTab {
    nonisolated static let name = "profile"
    /// A website without the function answers false
    nonisolated static let question = "typeof window.mspHasUnsavedWork==='function'&&window.mspHasUnsavedWork()===true"

    /// Pure (MeTabTests). `screens`: the tab's stack, its menu included; `moving`: a push or pop still runs on it
    nonisolated static func goesBackToTheMenu(tab: String, screens: Int, moving: Bool, unsavedWork: Bool) -> Bool {
        tab == name && screens > 1 && !moving && !unsavedWork
    }

    /// Whether `screen` is in Me's own stack (not in a sheet over it): no other tab's page is ever asked
    static func holds(_ screen: UIViewController) -> Bool {
        guard let stack = screen.navigationController, let controller = stack.tabBarController as? HotwireTabBarController,
              let tab = HotwireTab.all.first(where: { $0.name == name }) else { return false }
        return controller.navigator(for: tab)?.rootViewController === stack
    }

    /// The tab of `stack` was tapped and is not shown yet. A page still busy with something has not answered: it stays
    static func willOpen(_ tab: HotwireTab, stack: UINavigationController) {
        guard goesBackToTheMenu(
            tab: tab.name,
            screens: stack.viewControllers.count,
            moving: stack.transitionCoordinator != nil,
            unsavedWork: (stack.topViewController as? MspWebViewController).map { $0.hadUnsavedWork ?? true } ?? false
        ) else { return }
        CrashReporting.breadcrumb("tab", "me back to its menu")
        stack.popToRootViewController(animated: false)
    }
}
