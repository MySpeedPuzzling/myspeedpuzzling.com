import HotwireNative
import UIKit

// The five places of the site's navigation (docs/features/navigation/README.md D1). The app only knows
// locale-free entry URLs; the server redirects each to the page in the player's language
// (docs/features/mobile-apps/README.md D4). Changing this list needs a store release.
extension HotwireTab {
    static let all: [HotwireTab] = ["home", "puzzles", "add", "community", "profile"].map(tab)

    // Icons: TabBar.swift (outline when idle, fill when selected, Add as a coral disc)
    private static func tab(_ name: String) -> HotwireTab {
        HotwireTab(
            title: NSLocalizedString("tab.\(name)", comment: "Tab bar title"),
            image: TabIcons.images(tab: name).idle,
            // iOS 17 only (UITabBarItem); iOS 18+ gets it from MspTabBarController.prepare (TabBar.swift)
            selectedImage: TabIcons.images(tab: name).selected,
            url: Environment.baseURL.appendingPathComponent("native/tab/\(name)")
        )
    }
}
