import HotwireNative
import UIKit

// The five places of the site's navigation (docs/features/navigation/README.md D1). The app only knows
// locale-free entry URLs; the server redirects each to the page in the player's language
// (docs/features/mobile-apps/README.md D4). Changing this list needs a store release.
extension HotwireTab {
    static let all: [HotwireTab] = [
        tab("home", "house.fill"),
        tab("puzzles", "puzzlepiece.extension.fill"),
        tab("add", "plus.circle.fill"),
        tab("community", "person.2.fill"),
        tab("profile", "person.crop.circle.fill"),
    ]

    private static func tab(_ name: String, _ symbol: String) -> HotwireTab {
        HotwireTab(
            title: NSLocalizedString("tab.\(name)", comment: "Tab bar title"),
            image: UIImage(systemName: symbol)!,
            url: Environment.baseURL.appendingPathComponent("native/tab/\(name)")
        )
    }
}
