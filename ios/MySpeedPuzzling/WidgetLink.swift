import HotwireNative
import UIKit

/// A tap on a home-screen widget (ios/MySpeedPuzzlingWidget) opens the app with one of two shapes
/// (docs/features/mobile-apps/widget.md):
/// - `com.myspeedpuzzling.app:/widget/tab/<name>` (the community widget): the community's live feed
///   (`/native/widget/open`, which the server redirects to the page in the player's language) opens in that tab;
/// - `com.myspeedpuzzling.app:/widget/shortcut/<name>` (the quick-add widget): exactly the home-screen quick action of
///   that name (`/native/shortcut/<name>`, IncomingLinks.shortcutURL) - add, stopwatch or scan only.
/// Both go through the links' `openIncoming`, which also waits for a tab that was never opened. A widget only names a
/// tab or an action, never a URL; any other link is left alone.
enum WidgetLink {
    static let openPath = "native/widget/open"

    /// The actions the quick-add widget may trigger - a subset of the app's quick actions
    static let shortcuts: Set<String> = ["add", "stopwatch", "scan"]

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
        guard url.scheme == "com.myspeedpuzzling.app", url.host == nil else { return nil }
        let parts = url.path.split(separator: "/", omittingEmptySubsequences: false)
        guard parts.count == 4, parts[0] == "", parts[1] == "widget", parts[2] == "shortcut" else { return nil }
        let name = String(parts[3])
        return shortcuts.contains(name) ? name : nil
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
        guard let tab = contexts.lazy.compactMap({ tab(for: $0.url) }).first else { return false }
        return controller.openIncoming(Environment.baseURL.appendingPathComponent(openPath), fallbackTab: tab)
    }
}
