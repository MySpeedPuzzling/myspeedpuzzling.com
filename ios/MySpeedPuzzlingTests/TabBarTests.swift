import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// The tab bar of proposal C (docs/features/mobile-apps/native-chrome.md "Tab bar"): which image each tab shows per
/// iOS generation, and that every asset is bundled.
@MainActor
final class TabBarTests: XCTestCase {
    private let glyphTabs = ["home", "puzzles", "community", "profile"]

    func testIOS261AndNewerShowAGreyOutlineAndACoralFill() {
        for tab in glyphTabs {
            let choice = TabIcons.choice(tab: tab, strategy: .selectedImage)
            XCTAssertEqual(choice.idle.rendering, .idleGrey, tab)
            XCTAssertEqual(choice.selected?.rendering, .selectedCoral, tab)
            if choice.idle.source == .asset {
                XCTAssertEqual(choice.selected?.asset, choice.idle.asset + "Selected", tab)
            }
        }
    }

    /// Jan 2026-12-06: Puzzles is Apple's own piece on iOS - outline idle, fill selected - drawn on the glyphs' line
    func testPuzzlesIsTheSFSymbolPiece() {
        for strategy in [TabIcons.Strategy.selectedImage, .tintOnly, .tabBarItem] {
            let choice = TabIcons.choice(tab: "puzzles", strategy: strategy)
            XCTAssertEqual(choice.idle.source, .symbol)
            XCTAssertEqual(choice.idle.asset, "puzzlepiece")
            if let selected = choice.selected {
                XCTAssertEqual(selected, TabIcons.Choice(asset: "puzzlepiece.fill", rendering: .selectedCoral, source: .symbol))
            }
        }
        XCTAssertNil(UIImage(named: "TabPuzzles"), "the old image set is gone")
    }

    /// Like the image sets: as tall as they are, the symbol's visible bottom on the image's bottom edge, centred across
    func testTheSymbolEndsOnTheGlyphsLine() throws {
        for name in ["puzzlepiece", "puzzlepiece.fill"] {
            let image = try XCTUnwrap(TabSymbol.image(named: name), name)
            XCTAssertEqual(image.size.height, TabSymbol.canvas, accuracy: 1 / image.scale, name)
            XCTAssertGreaterThanOrEqual(image.size.width, TabSymbol.canvas, name)
            XCTAssertEqual(image.renderingMode, .alwaysTemplate, name)
            let ink = try XCTUnwrap(TabSymbol.inkBounds(of: image), name)
            XCTAssertEqual(ink.maxY, image.size.height, accuracy: 1 / image.scale + 0.01, name)
            XCTAssertEqual(ink.midX, image.size.width / 2, accuracy: 1 / image.scale + 0.01, name)
            XCTAssertGreaterThan(ink.minX, 0, "not clipped: \(name)")
        }
    }

    func testIOS18To26ShowTheOutlineTintedByTheBar() {
        for tab in glyphTabs {
            let choice = TabIcons.choice(tab: tab, strategy: .tintOnly)
            XCTAssertEqual(choice.idle.rendering, .template, tab)
            XCTAssertNil(choice.selected, tab)
        }
    }

    func testIOS17TintsTheOutlineAndColoursTheFill() {
        for tab in glyphTabs {
            let choice = TabIcons.choice(tab: tab, strategy: .tabBarItem)
            XCTAssertEqual(choice.idle.rendering, .template, tab)
            XCTAssertEqual(choice.selected?.rendering, .selectedCoral, tab)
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
        // Room under the picture, so the ring keeps off the label (Jan 2026-12-03)
        // (the renderer rounds the height to whole pixels)
        XCTAssertEqual(states.idle.size.height, states.idle.size.width + ProfileTabAvatar.liftBelow, accuracy: 0.5)
        XCTAssertEqual(states.selected.renderingMode, .alwaysOriginal)
    }

    /// A picture that failed to download is tried again later, waiting longer each time
    func testAFailedPictureIsRetriedWithBackoff() {
        XCTAssertEqual(ProfileTabAvatar.nextRetryDelay(after: nil), 60)
        XCTAssertEqual(ProfileTabAvatar.nextRetryDelay(after: 60), 120)
        XCTAssertEqual(ProfileTabAvatar.nextRetryDelay(after: 480), 960)
        XCTAssertEqual(ProfileTabAvatar.nextRetryDelay(after: 960), 960)
    }

    /// Jan 2026-12-03: the selected label is the darker coral (AA for text), the icon stays the brighter one (graphics)
    func testSelectedLabelMeetsAAAndTheIconMeetsTheGraphicsRatio() {
        let lozenge = UIColor(red: 0xE8 / 255, green: 0xE6 / 255, blue: 0xE6 / 255, alpha: 1)
        let normal = UITraitCollection(accessibilityContrast: .normal)
        let high = UITraitCollection(accessibilityContrast: .high)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.selectedLabel, lozenge), 4.5)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.selectedIcon.resolvedColor(with: normal), lozenge), 3.0)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.selectedIcon.resolvedColor(with: high), lozenge), 4.5)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.idle, .white), 4.5)
    }

    private func contrast(_ a: UIColor, _ b: UIColor) -> Double {
        func luminance(_ color: UIColor) -> Double {
            var r: CGFloat = 0, g: CGFloat = 0, bl: CGFloat = 0, al: CGFloat = 0
            color.getRed(&r, green: &g, blue: &bl, alpha: &al)
            let lin = [r, g, bl].map { c -> Double in
                let v = Double(c)
                return v <= 0.03928 ? v / 12.92 : pow((v + 0.055) / 1.055, 2.4)
            }
            return 0.2126 * lin[0] + 0.7152 * lin[1] + 0.0722 * lin[2]
        }
        let (la, lb) = (luminance(a), luminance(b))
        return (max(la, lb) + 0.05) / (min(la, lb) + 0.05)
    }
}
