import HotwireNative
import UIKit

/// A tap on the home-screen widget (ios/MySpeedPuzzlingWidget) opens the app with
/// `com.myspeedpuzzling.app:/widget/tab/<name>`: the community's live feed (`/native/widget/open`, which the server
/// redirects to the page in the player's language) opens in that tab, through the links' `openIncoming` - which also
/// waits for a tab that was never opened (docs/features/mobile-apps/widget.md). The widget only names a tab, never a
/// URL; any other link is left alone.
enum WidgetLink {
    static let openPath = "native/widget/open"

    /// The tab name of a widget link, or nil
    static func tab(for url: URL) -> String? {
        guard url.scheme == "com.myspeedpuzzling.app" else { return nil }
        let parts = url.path.split(separator: "/")
        guard parts.count == 3, parts[0] == "widget", parts[1] == "tab" else { return nil }
        let name = String(parts[2])
        return HotwireTab.all.contains { $0.url.lastPathComponent == name } ? name : nil
    }

    /// True when one of the URLs was a widget link and its tab now opens the feed
    @discardableResult
    static func open(_ contexts: Set<UIOpenURLContext>, in controller: HotwireTabBarController) -> Bool {
        guard let tab = contexts.lazy.compactMap({ tab(for: $0.url) }).first else { return false }
        return controller.openIncoming(Environment.baseURL.appendingPathComponent(openPath), fallbackTab: tab)
    }
}
