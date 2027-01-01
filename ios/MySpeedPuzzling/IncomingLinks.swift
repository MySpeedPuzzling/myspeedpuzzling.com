import HotwireNative
import UIKit

/// Links that open the app (universal links) and the home-screen quick actions
/// (docs/features/mobile-apps/links-and-quick-actions.md).
///
/// Which links reach the app is decided by the server's apple-app-site-association (a short allow-list: a puzzle, a
/// result, a player profile, "Your registration" of an event, the e-mailed sign-in, address confirmation, password reset
/// and account deletion links).
/// The app opens one on its own site, in the tab the path configuration names for it (property `tab`, NativePathConfiguration on the server) - a URL without that property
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
              // A Debug build opens production's links on its own site: never a link carrying a secret there (sign-in,
              // address confirmation, password reset, account deletion, a stopwatch's code - it would travel to another host, maybe over
              // plain http)
              host == baseURL.host?.lowercased() || !carriesSecret(path: incoming.percentEncodedPath),
              var components = URLComponents(url: baseURL, resolvingAgainstBaseURL: false) else {
            return nil
        }

        components.percentEncodedPath = incoming.percentEncodedPath
        components.percentEncodedQuery = incoming.percentEncodedQuery
        components.fragment = nil

        return components.url
    }

    /// The links whose URL is the secret itself: the e-mailed ones, a shared stopwatch's code (NativeAppLinks::ROUTES on the server)
    static func carriesSecret(path: String) -> Bool {
        path.hasPrefix("/login-link/") || path == "/verify-email" || path.hasPrefix("/password-reset/")
            || path.hasPrefix("/delete-account/") || path.hasPrefix("/s/")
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
    /// Opens a link, quick action or push URL (already on the app's own site) in its tab: the one the path configuration
    /// names for it, else `fallbackTab` (a push names its own - PushCategory::tab() on the server). Returns false when the
    /// URL is not one the app routes.
    @discardableResult
    func openIncoming(_ url: URL, fallbackTab: String? = nil) -> Bool {
        let index = IncomingLinks.tabIndex(for: url)
            ?? fallbackTab.flatMap { tab in HotwireTab.all.firstIndex { $0.url.lastPathComponent == tab } }
        guard let index else { return false }

        // Close a modal (sign-in sheet) first: the link belongs on the tab's own stack
        presentedViewController?.dismiss(animated: false)

        if #available(iOS 18.0, *), tabs.indices.contains(index) {
            selectedTab = tabs[index]
        } else {
            selectedIndex = index
        }

        let navigator = activeNavigator
        let stack = navigator.rootViewController.viewControllers

        guard stack.isEmpty || Self.isStartingUp(stack) else {
            navigator.route(url)
            return true
        }

        // A lazily loaded tab that was never opened gets its root first, so Back leads somewhere. Its start URL
        // (/native/tab/<name>) redirects, and Hotwire finishes the redirect by replacing the top controller - a page
        // routed before that is replaced (seen on the Android emulator 2026-12-02 for a push; the same wait as Android's
        // routeWhenTabSettled): routed once the root shows its real page, checked every 100 ms, anyway after 20 s.
        // A tab loading in the background (TabPreload) and still on its start URL waits the same way.
        if stack.isEmpty {
            navigator.start()
        }
        Task { @MainActor in
            var settled = 0
            for _ in 0..<200 {
                try? await Task.sleep(nanoseconds: 100_000_000)
                let top = navigator.rootViewController.viewControllers.last as? Visitable
                let atRoot = top.map { !$0.currentVisitableURL.path.hasPrefix("/native/tab/") } ?? false
                settled = atRoot ? settled + 1 : 0
                if settled >= 3 { break }
            }
            navigator.route(url)
        }

        return true
    }

    /// The tab's only screen is still its start URL (`/native/tab/<name>`, before the redirect has been followed)
    static func isStartingUp(_ stack: [UIViewController]) -> Bool {
        guard stack.count == 1, let root = stack.first as? Visitable else { return false }
        return root.currentVisitableURL.path.hasPrefix("/native/tab/")
    }
}
