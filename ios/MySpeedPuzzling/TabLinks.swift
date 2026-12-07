import HotwireNative
import UIKit

/// A link on a page to another tab's start URL (`/native/tab/<name>`) switches to that tab, as a tap on the tab bar would,
/// instead of opening the tab's page inside the tab the link was on (docs/features/mobile-apps/native-chrome.md "Links to
/// a tab", Known issue #11: the guest Home's "Browse puzzles without an account" opened the puzzle list inside Home). The
/// tab shows its first screen (`selectTab(named:)` - the logo's way to Home). The server links a tab's start URL only for
/// shells advertising `TabLinksCapability`; older shells get the page's own URL and push it as before.
/// Mirrors android/.../TabLinks.kt.
enum TabLinks {
    /// The tab a link proposed in the tab starting at `fromStart` switches to: a plain link (advance) to exactly another
    /// tab's start URL on our site - nil for anything else (the tab's own start URL, a start-over's replace, a query,
    /// another host)
    static func tabToSwitchTo(url: URL, isAdvance: Bool, fromStart: URL, tabs: [String], baseURL: URL) -> String? {
        guard isAdvance,
              url.scheme == baseURL.scheme, url.host == baseURL.host, url.port == baseURL.port,
              url.query == nil,
              url.path.hasPrefix("/native/tab/") else { return nil }
        let name = String(url.path.dropFirst("/native/tab/".count))
        // Every tab starts at its own `/native/tab/<name>`
        guard tabs.contains(name), fromStart.lastPathComponent != name else { return nil }
        return name
    }
}

final class TabLinksRouteDecisionHandler: RouteDecisionHandler {
    let name = "tab-links"

    func matches(proposal: VisitProposal, configuration: Navigator.Configuration) -> Bool {
        tab(for: proposal, configuration: configuration) != nil
    }

    func handle(proposal: VisitProposal, configuration: Navigator.Configuration, navigator: Navigating) -> Router.Decision {
        guard let tab = tab(for: proposal, configuration: configuration),
              let controller = navigator.rootViewController.tabBarController as? HotwireTabBarController else {
            return .navigate
        }
        controller.selectTab(named: tab)
        return .cancel
    }

    private func tab(for proposal: VisitProposal, configuration: Navigator.Configuration) -> String? {
        TabLinks.tabToSwitchTo(
            url: proposal.url,
            isAdvance: proposal.options.action == .advance && proposal.context == .default,
            fromStart: configuration.startLocation,
            tabs: HotwireTab.all.map(\.url.lastPathComponent),
            baseURL: Environment.baseURL
        )
    }
}

/// Bridge component "tab-links": only a name - the server then links a tab's start URL where a page means that tab
final class TabLinksCapability: BridgeComponent {
    override class var name: String { "tab-links" }

    override func onReceive(message: Message) {}
}
