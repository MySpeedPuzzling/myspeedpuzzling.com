import HotwireNative
import UIKit

/// A tap on a home-screen widget (ios/MySpeedPuzzlingWidget) opens the app with one of three shapes
/// (docs/features/mobile-apps/widget.md):
/// - `com.myspeedpuzzling.app:/widget/tab/<name>` (the community widget): the community's live feed
///   (`/native/widget/open`, which the server redirects to the page in the player's language) opens in that tab;
/// - `com.myspeedpuzzling.app:/widget/shortcut/<name>` (the quick-add widget): exactly the home-screen quick action of
///   that name (`/native/shortcut/<name>`, IncomingLinks.shortcutURL) - add, stopwatch or scan only;
/// - `com.myspeedpuzzling.app:/widget/stats/<name>` (My puzzling): the player's Statistics page of this `month` or `year`
///   in the Me tab, or with `sign-in` the Me tab itself, where a guest signs in;
/// - `com.myspeedpuzzling.app:/widget/following/<name>` (Puzzlers I follow): with `feed` the Home tab's catch-up feed of
///   the followed puzzlers (`/native/widget/open?show=following`, as Android), with `sign-in` the Me tab.
/// All go through the links' `openIncoming`, which also waits for a tab that was never opened. A widget only names a
/// tab, an action or a period, never a URL; any other link is left alone.
enum WidgetLink {
    static let openPath = "native/widget/open"

    /// The actions the quick-add widget may trigger - a subset of the app's quick actions
    static let shortcuts: Set<String> = ["add", "stopwatch", "scan"]

    /// The tab of the player's own pages: `/native/tab/profile`, labelled "Me"
    static let statsTab = "profile"

    /// The tab of the catch-up feed
    static let followingTab = "home"

    /// What a Puzzlers I follow widget may ask for
    enum Following: String {
        case feed
        case signIn = "sign-in"
    }

    /// What a My puzzling widget may ask for
    enum Stats: Equatable {
        case period(StatsPeriod)
        case signIn
    }

    /// The tab name of a widget link, or nil
    static func tab(for url: URL) -> String? {
        guard url.scheme == "com.myspeedpuzzling.app" else { return nil }
        let parts = url.path.split(separator: "/")
        guard parts.count == 3, parts[0] == "widget", parts[1] == "tab" else { return nil }
        let name = String(parts[2])
        return HotwireTab.all.contains { $0.url.lastPathComponent == name } ? name : nil
    }

    /// The quick action a quick-add widget link names, or nil: only `com.myspeedpuzzling.app:/widget/shortcut/<name>`
    /// (no host) with a whitelisted name
    static func shortcut(for url: URL) -> String? {
        name(of: "shortcut", in: url).flatMap { shortcuts.contains($0) ? $0 : nil }
    }

    /// What a My puzzling link asks for, or nil: only `com.myspeedpuzzling.app:/widget/stats/<name>` with a known name
    static func stats(for url: URL) -> Stats? {
        guard let name = name(of: "stats", in: url) else { return nil }
        return name == "sign-in" ? .signIn : StatsPeriod(rawValue: name).map(Stats.period)
    }

    /// What a Puzzlers I follow link asks for, or nil: only `com.myspeedpuzzling.app:/widget/following/<name>`
    static func following(for url: URL) -> Following? {
        name(of: "following", in: url).flatMap(Following.init(rawValue:))
    }

    /// The feed of the followed puzzlers (the server redirects to Home in the player's language)
    static func followingURL(baseURL: URL) -> URL {
        baseURL.appendingPathComponent(openPath).appending(queryItems: [URLQueryItem(name: "show", value: "following")])
    }

    /// The page of a period: a server that does not know `period` yet opens the Statistics page all the same
    static func statsURL(_ period: StatsPeriod, baseURL: URL) -> URL {
        baseURL.appendingPathComponent(openPath).appending(queryItems: [
            URLQueryItem(name: "show", value: "me"),
            URLQueryItem(name: "period", value: period.rawValue),
        ])
    }

    private static func name(of kind: String, in url: URL) -> String? {
        guard url.scheme == "com.myspeedpuzzling.app", url.host == nil else { return nil }
        let parts = url.path.split(separator: "/", omittingEmptySubsequences: false)
        guard parts.count == 4, parts[0] == "", parts[1] == "widget", parts[2] == kind else { return nil }
        return String(parts[3])
    }

    /// The page a quick-add widget link opens on the app's own site, or nil
    static func shortcutURL(for url: URL, baseURL: URL) -> URL? {
        guard let name = shortcut(for: url) else { return nil }
        return IncomingLinks.shortcutURL(type: IncomingLinks.shortcutTypePrefix + name, baseURL: baseURL)
    }

    /// True when one of the URLs was a widget link and its page now opens
    @discardableResult
    static func open(_ contexts: Set<UIOpenURLContext>, in controller: HotwireTabBarController) -> Bool {
        if let url = contexts.lazy.compactMap({ shortcutURL(for: $0.url, baseURL: Environment.baseURL) }).first {
            return controller.openIncoming(url)
        }
        switch contexts.lazy.compactMap({ following(for: $0.url) }).first {
        case .feed:
            return controller.openIncoming(followingURL(baseURL: Environment.baseURL), fallbackTab: followingTab)
        case .signIn:
            controller.presentedViewController?.dismiss(animated: false)
            controller.selectTab(named: statsTab)
            return true
        case nil:
            break
        }
        switch contexts.lazy.compactMap({ stats(for: $0.url) }).first {
        case .period(let period):
            return controller.openIncoming(statsURL(period, baseURL: Environment.baseURL), fallbackTab: statsTab)
        case .signIn:
            // Nothing to open on top: the tab's own first screen is a guest's sign-in gate
            controller.presentedViewController?.dismiss(animated: false)
            controller.selectTab(named: statsTab)
            return true
        case nil:
            break
        }
        guard let tab = contexts.lazy.compactMap({ tab(for: $0.url) }).first else { return false }
        return controller.openIncoming(Environment.baseURL.appendingPathComponent(openPath), fallbackTab: tab)
    }
}
