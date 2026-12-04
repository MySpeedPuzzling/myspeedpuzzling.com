import HotwireNative
import UIKit

/// The add-a-time flow in the apps (docs/features/mobile-apps/native-chrome.md WP13, Jan 2026-12-02): after saving,
/// Back never shows the emptied form, and the Add tab never strands on a result page.
///
/// - A result page (path property `form_result`) replaces the form it came from - unless that form is the tab's root
///   (the Add tab): then it is pushed, so the tab's root stays a form.
/// - The form (path property `add_form`) opened inside the Add tab goes back to the tab's root form, loaded fresh (a form
///   for one puzzle on top of it), so the tab never stacks form → result → form → result. Elsewhere a form opened from
///   a result page replaces it.
/// - Re-tapping the Add tab always goes back to its root form, loaded fresh (MspTabBarController).
///
/// Old shells ignore both properties and push as before. Registered first among the route decision handlers after
/// the system browser's; it routes the proposal itself (marked, so it does not see it twice).
final class AddFlowRouteDecisionHandler: RouteDecisionHandler {
    let name = "add-flow"

    static let routedMark = "msp_add_flow_routed"

    func matches(proposal: VisitProposal, configuration: Navigator.Configuration) -> Bool {
        proposal.properties[Self.routedMark] == nil
            && proposal.options.action == .advance
            && proposal.context == .default
            && (proposal.properties["form_result"] as? Bool == true || proposal.properties["add_form"] as? Bool == true)
    }

    func handle(proposal: VisitProposal, configuration: Navigator.Configuration, navigator: Navigating) -> Router.Decision {
        let stack = navigator.rootViewController.viewControllers
        let topURL = (stack.last as? Visitable)?.currentVisitableURL
        let topIsResult = topURL.map { Hotwire.config.pathConfiguration.properties(for: $0)["form_result"] as? Bool == true } ?? false
        var properties = proposal.properties
        properties[Self.routedMark] = true
        let marked = { (action: VisitAction) in
            VisitProposal(url: proposal.url, options: VisitOptions(action: action, response: proposal.options.response), properties: properties, parameters: proposal.parameters)
        }

        if proposal.properties["add_form"] as? Bool == true {
            if Self.isAddTab(configuration) {
                // Back to the tab's root form, loaded fresh; a form for one puzzle goes on top of it
                navigator.clearAll(animated: false)
                if Self.isForOnePuzzle(proposal.url) {
                    navigator.route(marked(.advance))
                }
            } else {
                navigator.route(marked(topIsResult ? .replace : .advance))
            }
        } else {
            // A result page over a pushed form replaces it; over the tab's root form it is pushed
            navigator.route(marked(stack.count > 1 ? .replace : .advance))
        }

        return .cancel
    }

    /// The add form for one puzzle (`/en/puzzle-add/{puzzleId}`), not the tab's own blank form.
    static func isForOnePuzzle(_ url: URL) -> Bool {
        UUID(uuidString: url.lastPathComponent) != nil
    }

    static func isAddTab(_ configuration: Navigator.Configuration) -> Bool {
        configuration.startLocation.path.hasSuffix("/native/tab/add")
    }
}

/// The tab bar: re-tapping the Add tab starts it over from its start URL (a fresh form), whatever it shows. Its icons:
/// TabBar.swift.
final class MspTabBarController: HotwireTabBarController {
    /// The player's picture for the Profile tab, idle and selected (TopBar.swift ProfileTabAvatar); nil = a guest's icon
    var profileImages: (idle: UIImage, selected: UIImage)? {
        didSet { refreshProfileImage() }
    }

    /// Hotwire's `load()` sets the tabs: their images are put in before they reach the bar (TabBar.swift)
    @available(iOS 18.0, *)
    override var tabs: [UITab] {
        get { super.tabs }
        set {
            prepare(newValue)
            super.tabs = newValue
        }
    }

    @objc func tabBarController(_ tabBarController: UITabBarController, shouldSelect viewController: UIViewController) -> Bool {
        if viewController === selectedViewController {
            reselected(viewController)
        }
        return true
    }

    @available(iOS 18.0, *)
    @objc func tabBarController(_ tabBarController: UITabBarController, shouldSelectTab tab: UITab) -> Bool {
        if tab === selectedTab, let viewController = tab.viewController {
            reselected(viewController)
        }
        return true
    }

    /// A tap on the tab already in front: Add starts over; any other tab on its first screen scrolls to the top, as in
    /// every iOS app (review R1-14) - deeper in, UIKit pops back to the first screen itself
    private func reselected(_ viewController: UIViewController) {
        if startAddTabOverIfShown(viewController) { return }
        guard let navigator = HotwireTab.all.compactMap({ navigator(for: $0) }).first(where: { $0.rootViewController === viewController }) else { return }
        scrollToTopIfAtRoot(navigator)
    }

    /// Back to the root form and a fresh load of it (`clearAll` pops and reloads the root), whatever it showed; false
    /// when the tab is not Add
    @discardableResult
    private func startAddTabOverIfShown(_ viewController: UIViewController) -> Bool {
        guard let addTab = HotwireTab.all.first(where: { $0.url.path.hasSuffix("/native/tab/add") }),
              let navigator = navigator(for: addTab),
              navigator.rootViewController === viewController else { return false }

        if !navigator.rootViewController.viewControllers.isEmpty {
            navigator.clearAll(animated: false)
        }
        return true
    }
}

extension HotwireTabBarController {
    /// The tab's first screen, nothing over it: back to the top of the page (a re-tap of the tab, the logo)
    func scrollToTopIfAtRoot(_ navigator: Navigator) {
        let stack = navigator.rootViewController
        guard stack.viewControllers.count == 1, stack.presentedViewController == nil,
              let scrollView = (stack.topViewController as? Visitable)?.visitableView.webView?.scrollView else { return }

        scrollView.setContentOffset(CGPoint(x: -scrollView.adjustedContentInset.left, y: -scrollView.adjustedContentInset.top), animated: true)
    }
}
