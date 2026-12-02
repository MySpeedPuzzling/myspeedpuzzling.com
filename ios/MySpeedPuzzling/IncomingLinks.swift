import HotwireNative
import UIKit

/// Links that open the app (universal links) and the home-screen quick actions
/// (docs/features/mobile-apps/links-and-quick-actions.md).
///
/// Which links reach the app is decided by the server's apple-app-site-association (a short allow-list: a puzzle, a
/// result, a player profile, the e-mailed sign-in link). The app opens one on its own site, in the tab the path
/// configuration names for it (property `tab`, NativePathConfiguration on the server) - a URL without that property
/// is not a link the app routes and goes to Safari instead. Quick actions open locale-free `/native/shortcut/{name}`
/// redirects the same way.
enum IncomingLinks {
    /// The host whose links open the app (Info.plist MSPLinkHost = the build setting MSP_LINK_HOST, also used in
    /// MySpeedPuzzling.entitlements).
    static let linkHost: String = (Bundle.main.object(forInfoDictionaryKey: "MSPLinkHost") as? String) ?? ""

    /// Quick action types in Info.plist (UIApplicationShortcutItems): `com.myspeedpuzzling.app.shortcut.<name>`.
    static let shortcutTypePrefix = "com.myspeedpuzzling.app.shortcut."

    /// Matches NativeShortcutController on the server; never rename one (compiled into the app).
    static let shortcuts: Set<String> = ["add", "stopwatch", "scan", "search"]

    /// The same path and query on the app's own site, or nil when the link is not one of ours.
    static func appURL(for link: URL, linkHost: String, baseURL: URL) -> URL? {
        guard link.scheme == "https",
              let host = link.host?.lowercased(),
              host == linkHost.lowercased() || host == baseURL.host?.lowercased(),
              let incoming = URLComponents(url: link, resolvingAgainstBaseURL: false),
              incoming.percentEncodedPath.hasPrefix("/"),
              // Never the app's own machinery (the sign-in hand-off, tab start URLs) from outside
              !incoming.percentEncodedPath.hasPrefix("/native/"),
              // A Debug build opens production's links on its own site: never a sign-in link there (its secret would
              // travel to another host, maybe over plain http)
              host == baseURL.host?.lowercased() || !incoming.percentEncodedPath.hasPrefix("/login-link/"),
              var components = URLComponents(url: baseURL, resolvingAgainstBaseURL: false) else {
            return nil
        }

        components.percentEncodedPath = incoming.percentEncodedPath
        components.percentEncodedQuery = incoming.percentEncodedQuery
        components.fragment = nil

        return components.url
    }

    static func shortcutURL(type: String, baseURL: URL) -> URL? {
        guard type.hasPrefix(shortcutTypePrefix) else { return nil }

        let name = String(type.dropFirst(shortcutTypePrefix.count))
        guard shortcuts.contains(name) else { return nil }

        return baseURL.appendingPathComponent("native/shortcut/\(name)")
    }

    /// The index in HotwireTab.all of the tab the path configuration names for this URL, or nil.
    static func tabIndex(for url: URL) -> Int? {
        guard let tab = Hotwire.config.pathConfiguration.properties(for: url)["tab"] as? String else { return nil }

        return HotwireTab.all.firstIndex { $0.url.lastPathComponent == tab }
    }
}

extension HotwireTabBarController {
    /// Opens a link or quick action URL (already on the app's own site) in its tab. Returns false when the URL is not
    /// one the app routes.
    @discardableResult
    func openIncoming(_ url: URL) -> Bool {
        guard let index = IncomingLinks.tabIndex(for: url) else { return false }

        // Close a modal (sign-in sheet) first: the link belongs on the tab's own stack
        presentedViewController?.dismiss(animated: false)

        if #available(iOS 18.0, *), tabs.indices.contains(index) {
            selectedTab = tabs[index]
        } else {
            selectedIndex = index
        }

        // A lazily loaded tab that was never opened has no page yet (start() does nothing on a started tab)
        activeNavigator.start()
        activeNavigator.route(url)

        return true
    }
}
