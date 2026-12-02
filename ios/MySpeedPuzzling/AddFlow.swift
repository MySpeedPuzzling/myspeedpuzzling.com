import HotwireNative
import UIKit

/// The add-a-time flow in the apps (docs/features/mobile-apps/native-chrome.md WP13, Jan 2026-12-02): after saving,
/// Back never shows the emptied form, and the Add tab never strands on a result page.
///
/// - A result page (path property `form_result`) replaces the form it came from - unless that form is the tab's root
///   (the Add tab): then it is pushed, so the tab's root stays a form.
/// - The form (path property `add_form`) opened inside the Add tab starts the tab over with it as the root, so the
///   tab never stacks form → result → form → result. Elsewhere a form opened from a result page replaces it.
/// - Re-tapping the Add tab always starts it over from its start URL (MspTabBarController).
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
        var action = VisitAction.advance

        if proposal.properties["add_form"] as? Bool == true {
            if Self.isAddTab(configuration) {
                properties["presentation"] = "replace_root"
                action = .replace
            } else if topIsResult {
                action = .replace
            }
        } else if stack.count > 1 {
            // A result page over a pushed form replaces it; over the tab's root form it is pushed
            action = .replace
        }

        navigator.route(VisitProposal(url: proposal.url, options: VisitOptions(action: action, response: proposal.options.response), properties: properties, parameters: proposal.parameters))

        return .cancel
    }

    static func isAddTab(_ configuration: Navigator.Configuration) -> Bool {
        configuration.startLocation.path.hasSuffix("/native/tab/add")
    }
}

/// The tab bar: re-tapping the Add tab starts it over from its start URL (a fresh form), whatever it shows.
final class MspTabBarController: HotwireTabBarController {
    @objc func tabBarController(_ tabBarController: UITabBarController, shouldSelect viewController: UIViewController) -> Bool {
        if viewController === selectedViewController {
            startAddTabOverIfShown(viewController)
        }
        return true
    }

    @available(iOS 18.0, *)
    @objc func tabBarController(_ tabBarController: UITabBarController, shouldSelectTab tab: UITab) -> Bool {
        if tab === selectedTab, let viewController = tab.viewController {
            startAddTabOverIfShown(viewController)
        }
        return true
    }

    private func startAddTabOverIfShown(_ viewController: UIViewController) {
        guard let addTab = HotwireTab.all.first(where: { $0.url.path.hasSuffix("/native/tab/add") }),
              let navigator = navigator(for: addTab),
              navigator.rootViewController === viewController,
              !navigator.rootViewController.viewControllers.isEmpty else { return }

        navigator.route(VisitProposal(
            url: addTab.url,
            options: VisitOptions(action: .replace),
            properties: ["context": "default", "presentation": "replace_root", "animated": false]
        ))
    }
}
