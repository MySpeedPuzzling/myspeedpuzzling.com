import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// The tab bar of proposal C (docs/features/mobile-apps/native-chrome.md "Tab bar"): which image each tab shows per
/// iOS generation, and that every asset is bundled.
@MainActor
final class TabBarTests: XCTestCase {
    private let glyphTabs = ["home", "puzzles", "community", "profile"]

    func testIOS261AndNewerShowAGreyOutlineAndATintedFill() {
        for tab in glyphTabs {
            let choice = TabIcons.choice(tab: tab, strategy: .selectedImage)
            XCTAssertEqual(choice.idle.rendering, .idleGrey, tab)
            XCTAssertEqual(choice.selected?.rendering, .template, tab)
            XCTAssertEqual(choice.selected?.asset, choice.idle.asset + "Selected", tab)
        }
    }

    func testIOS18To26ShowTheOutlineTintedByTheBar() {
        for tab in glyphTabs {
            let choice = TabIcons.choice(tab: tab, strategy: .tintOnly)
            XCTAssertEqual(choice.idle.rendering, .template, tab)
            XCTAssertNil(choice.selected, tab)
        }
    }

    func testIOS17HasBothGlyphsAsTemplates() {
        for tab in glyphTabs {
            let choice = TabIcons.choice(tab: tab, strategy: .tabBarItem)
            XCTAssertEqual(choice.idle.rendering, .template, tab)
            XCTAssertEqual(choice.selected?.rendering, .template, tab)
            XCTAssertNotEqual(choice.selected?.asset, choice.idle.asset, tab)
        }
    }

    func testAddIsTheSameUntintedDiscInEveryState() {
        for strategy in [TabIcons.Strategy.selectedImage, .tintOnly, .tabBarItem] {
            let choice = TabIcons.choice(tab: "add", strategy: strategy)
            XCTAssertEqual(choice.idle, TabIcons.Choice(asset: "TabAdd", rendering: .original))
            if let selected = choice.selected {
                XCTAssertEqual(selected, choice.idle)
            }
        }
    }

    func testEveryTabImageIsBundled() {
        for tab in HotwireTab.all.map({ $0.url.lastPathComponent }) {
            for strategy in [TabIcons.Strategy.selectedImage, .tintOnly, .tabBarItem] {
                let choice = TabIcons.choice(tab: tab, strategy: strategy)
                XCTAssertNotNil(TabIcons.image(choice.idle), "\(tab) \(strategy)")
                if let selected = choice.selected {
                    XCTAssertNotNil(TabIcons.image(selected), "\(tab) \(strategy)")
                }
            }
        }
        XCTAssertNotNil(Bundle.main.url(forResource: "LICENSE-phosphor", withExtension: "txt"), "the icons' MIT notice ships with the app")
    }

    func testTheRingedPictureKeepsThePictureInPlace() {
        let picture = UIGraphicsImageRenderer(size: CGSize(width: 10, height: 10)).image { _ in }
        let states = ProfileTabAvatar.states(of: picture)
        XCTAssertEqual(states.idle.size, states.selected.size)
        XCTAssertEqual(states.idle.size.width, ProfileTabAvatar.size + 2 * (ProfileTabAvatar.ringGap + ProfileTabAvatar.ringWidth))
        XCTAssertEqual(states.selected.renderingMode, .alwaysOriginal)
    }
}
