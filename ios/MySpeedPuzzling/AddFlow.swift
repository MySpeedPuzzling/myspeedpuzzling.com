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
/// - Re-tapping the Add tab from a pushed page goes back to its root form, loaded fresh; on the root form it scrolls to
///   the top (F11, MspTabBarController / TabRetap).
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

/// A home-screen quick action (`/native/shortcut/add|stopwatch`) opened in the Add tab while that tab shows only a
/// guest's sign-in gate: the quick action's page - the same gate, with the quick action's words and destination (`for`)
/// - takes the gate's place instead of being pushed over it. Pushed, the tab held two gates and Back showed the second.
/// Every other case is pushed as before (a signed-in player's form below, a page pushed on the gate, another tab).
final class QuickActionGateRouteDecisionHandler: RouteDecisionHandler {
    let name = "quick-action-gate"

    static let routedMark = "msp_quick_action_routed"

    func matches(proposal: VisitProposal, configuration: Navigator.Configuration) -> Bool {
        proposal.properties[Self.routedMark] == nil
            && proposal.options.action == .advance
            && proposal.context == .default
            && proposal.url.path.hasPrefix("/native/shortcut/")
            && AddFlowRouteDecisionHandler.isAddTab(configuration)
    }

    func handle(proposal: VisitProposal, configuration: Navigator.Configuration, navigator: Navigating) -> Router.Decision {
        let stack = navigator.rootViewController
        let root = stack.viewControllers.first as? Visitable
        let rootURL = root?.visitableView.webView?.url ?? root?.currentVisitableURL
        var properties = proposal.properties
        properties[Self.routedMark] = true

        let action: VisitAction = Self.replacesTheGate(
            screens: stack.viewControllers.count,
            presenting: stack.presentedViewController != nil,
            rootIsAddForm: rootURL.map { Hotwire.config.pathConfiguration.properties(for: $0)["add_form"] as? Bool == true } ?? true
        ) ? .replace : .advance
        navigator.route(VisitProposal(url: proposal.url, options: VisitOptions(action: action), properties: properties, parameters: proposal.parameters))

        return .cancel
    }

    /// The Add tab shows one screen, not the add form (a guest's gate) and nothing over it: the quick action replaces it
    static func replacesTheGate(screens: Int, presenting: Bool, rootIsAddForm: Bool) -> Bool {
        screens == 1 && !presenting && !rootIsAddForm
    }
}

/// The tab bar: what a re-tap does (TabRetap). Its icons: TabBar.swift.
final class MspTabBarController: HotwireTabBarController {
    /// The player's picture for the Profile tab, idle and selected (TopBar.swift ProfileTabAvatar); nil = a guest's icon
    var profileImages: (idle: UIImage, selected: UIImage)? {
        didSet {
            refreshProfileImage()
            updateContrast(attempts: 10)
        }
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

    /// The bar's look on iOS 26+: the white plate, the selected tab's colour and line (TabBarContrast.swift)
    private let contrast = TabBarContrast()

    override func viewDidLayoutSubviews() {
        super.viewDidLayoutSubviews()
        updateContrast(attempts: 10)
    }

    private var windowSize: (width: CGFloat, isWide: Bool)?

    /// Tabs at the bottom in a wide window that has no room for all of them (TabsPlace.bottomWhereNotAllFits). UIKit moves them
    /// as when a window gets narrow: the screens stay, only the bar changes. Called by RootController before each layout
    func placeTabs(width: CGFloat, isWide: Bool, bottomWhereNotAllFits: Bool = TabsPlace.bottomWhereNotAllFits) {
        windowSize = (width, isWide)
        guard bottomWhereNotAllFits, traitCollection.userInterfaceIdiom == .pad else { return }
        let atBottom = isWide && !TabsPlace.allFits(HotwireTab.all.map { HotwireTab.title($0.name) }, in: width)
        guard atBottom != traitOverrides.contains(UITraitHorizontalSizeClass.self) else { return }
        if atBottom {
            traitOverrides.horizontalSizeClass = .compact
        } else {
            traitOverrides.remove(UITraitHorizontalSizeClass.self)
        }
    }

    /// The tabs have other words
    func placeTabsAgain() {
        guard let windowSize else { return }
        placeTabs(width: windowSize.width, isWide: windowSize.isWide)
    }

    /// The bar lays its buttons out after this controller's own layout: tried again until they are there (at most a second)
    private func updateContrast(attempts: Int) {
        DispatchQueue.main.asyncAfter(deadline: .now() + (attempts == 10 ? 0 : 0.1)) { [weak self] in
            // At the top of an iPad's window the tabs are words between our buttons: nothing to put behind them
            guard let self, !TabsPlace.isAtTop(in: self), !self.contrast.update(self.tabBar, selectedIndex: self.selectedIndex), attempts > 1 else { return }
            self.updateContrast(attempts: attempts - 1)
        }
    }

    /// Another tab is shown by a tap on the bar (ConnectionReturn: a page showing "No connection" tries again), called
    /// once the selection is in place
    var onTabShown: (() -> Void)?

    @objc func tabBarController(_ tabBarController: UITabBarController, shouldSelect viewController: UIViewController) -> Bool {
        if viewController === selectedViewController {
            reselected(viewController)
        } else {
            willOpen(viewController)
            DispatchQueue.main.async { [weak self] in self?.onTabShown?() }
        }
        return true
    }

    /// A tap on another tab, before it is shown: the trail of a crash or stuck-screen report (CrashReporting), and Me goes
    /// back to its menu (MeTab.swift)
    private func willOpen(_ viewController: UIViewController?) {
        guard let tab = HotwireTab.all.first(where: { navigator(for: $0)?.rootViewController === viewController }),
              let stack = navigator(for: tab)?.rootViewController else { return }
        CrashReporting.breadcrumb("tab", "tab selected \(tab.url.lastPathComponent)")
        MeTab.willOpen(tab, stack: stack)
    }

    @available(iOS 18.0, *)
    @objc func tabBarController(_ tabBarController: UITabBarController, shouldSelectTab tab: UITab) -> Bool {
        if tab === selectedTab, let viewController = tab.viewController {
            reselected(viewController)
        } else {
            willOpen(tab.viewController)
            DispatchQueue.main.async { [weak self] in self?.onTabShown?() }
        }
        return true
    }

    /// A tap on the tab already in front (TabRetap): deeper in, back to the first screen (UIKit pops itself; Add's root
    /// form loads fresh); on the first screen the page's re-tap link (the Me tab's You page → the own profile) or else
    /// back to the top (review R1-14, F11: the Add form too - nothing typed is lost); Add's root showing anything but the
    /// form (a guest's gate) loads again
    private func reselected(_ viewController: UIViewController) {
        guard let tab = HotwireTab.all.first(where: { navigator(for: $0)?.rootViewController === viewController }),
              let navigator = navigator(for: tab) else { return }
        let stack = navigator.rootViewController
        let rootURL = (stack.viewControllers.first as? Visitable)?.visitableView.webView?.url
            ?? (stack.viewControllers.first as? Visitable)?.currentVisitableURL

        let rootIsAddForm = rootURL.map { Hotwire.config.pathConfiguration.properties(for: $0)["add_form"] as? Bool == true } ?? false
        switch TabRetap.decide(
            isAddTab: tab.url.path.hasSuffix("/native/tab/add"),
            atRoot: stack.viewControllers.count == 1 && stack.presentedViewController == nil,
            rootIsAddForm: rootIsAddForm
        ) {
        case .startOver:
            guard !stack.viewControllers.isEmpty else { break }
            if rootIsAddForm {
                // Back to the root and a fresh load of it (`clearAll` pops and reloads the root)
                navigator.clearAll(animated: false)
            } else {
                // A root that is not the form - a guest's gate, or the page a quick action's gate led to after signing
                // in (QuickActionGateRouteDecisionHandler: the stopwatch) - starts over from the tab's start URL, which
                // gives the form to a signed-in player (as SceneController.startOver: no landing at Home for a tab URL)
                navigator.route(VisitProposal(
                    url: tab.url,
                    options: VisitOptions(action: .replace),
                    properties: ["context": "default", "presentation": "replace_root", "animated": false]
                ))
            }
        case .popToRoot:
            break
        case .rootTap:
            followRetapLinkOrScrollToTop(navigator)
        }
    }

    /// The page's `[data-native-tab-retap]` link, tapped as the player would (pushed on the tab); a page without one
    /// scrolls to the top
    private func followRetapLinkOrScrollToTop(_ navigator: Navigator) {
        guard let webView = (navigator.rootViewController.topViewController as? Visitable)?.visitableView.webView else { return }
        webView.evaluateJavaScript(TabRetap.followLinkScript) { [weak self, weak navigator] result, _ in
            guard (result as? Bool) != true, let self, let navigator else { return }
            self.scrollToTopIfAtRoot(navigator)
        }
    }
}

/// What a tap on the tab in front does (docs/features/mobile-apps/native-chrome.md "Tab re-tap"; JVM twin
/// `AddFlow.reselect` in android AddFlow.kt)
enum TabRetap: Equatable {
    /// Add: back to its root, loaded fresh - from a pushed page (the recap after a save) or a root that is not the form
    case startOver
    /// Another tab deeper in: UIKit pops to the first screen itself
    case popToRoot
    /// On the first screen: the page's re-tap link, else scroll to the top
    case rootTap

    static func decide(isAddTab: Bool, atRoot: Bool, rootIsAddForm: Bool) -> TabRetap {
        switch (isAddTab, atRoot) {
        case (true, false): return .startOver
        case (false, false): return .popToRoot
        case (true, true): return rootIsAddForm ? .rootTap : .startOver
        case (false, true): return .rootTap
        }
    }

    /// Taps the page's re-tap link (Turbo routes it like a tap: pushed on the tab); true when there was one. A link to
    /// another origin is ignored (only the site's own pages are re-tap targets)
    static let followLinkScript = "(function(){var a=document.querySelector('a[data-native-tab-retap][href]');if(!a||a.origin!==location.origin)return false;a.click();return true})()"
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
