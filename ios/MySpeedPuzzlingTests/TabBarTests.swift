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

    /// The disc is a picture of its own for each look (build_tab_icons.py), in the palette's main colour
    func testTheAddDiscWearsTheLook() throws {
        for look in [Look.light, .dark] {
            let disc = try XCTUnwrap(TabIcons.image(TabIcons.Choice(asset: "TabAdd", rendering: .original), look: look))
            let ground = try XCTUnwrap(color(at: CGPoint(x: 15, y: 3), in: disc))
            var (red, green, blue, alpha): (CGFloat, CGFloat, CGFloat, CGFloat) = (0, 0, 0, 0)
            Palette.coral.resolvedColor(with: UITraitCollection(userInterfaceStyle: look.style)).getRed(&red, green: &green, blue: &blue, alpha: &alpha)
            XCTAssertEqual(ground.red, red, accuracy: 0.02, "\(look)")
            XCTAssertEqual(ground.blue, blue, accuracy: 0.02, "\(look)")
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

    func testTheRingedPictureKeepsThePictureInPlace() throws {
        let picture = UIGraphicsImageRenderer(size: CGSize(width: 10, height: 10)).image { context in
            UIColor.green.setFill()
            context.fill(CGRect(x: 0, y: 0, width: 10, height: 10))
        }
        let states = ProfileTabAvatar.states(of: picture)
        XCTAssertEqual(states.idle.size, states.selected.size)
        // As tall as the glyphs' images and drawn down to the edge: every icon ends on one line (Jan 2026-12-03; the
        // renderer rounds the height to whole pixels)
        XCTAssertEqual(states.idle.size.height, ProfileTabAvatar.glyphImageHeight, accuracy: 0.5)
        let middle = ProfileTabAvatar.size / 2
        for image in [states.idle, states.selected] {
            XCTAssertEqual(try XCTUnwrap(color(at: CGPoint(x: middle, y: middle), in: image)).red, 0, accuracy: 0.1, "the green picture")
        }
        let rim = CGPoint(x: middle, y: 25.3)
        XCTAssertEqual(try XCTUnwrap(color(at: rim, in: states.idle)).red, 0, accuracy: 0.1)
        XCTAssertGreaterThan(try XCTUnwrap(color(at: rim, in: states.selected)).red, 0.8, "the coral ring, on the rim")
        XCTAssertEqual(states.selected.renderingMode, .alwaysOriginal)
    }

    /// The initial is drawn once, the bar turns with the phone: coral in the light, purple in the dark, whichever came first
    func testTheInitialHasTheColourOfEachLook() throws {
        let states = ProfileTabAvatar.states(initials: "S")
        for image in [states.idle, states.selected] {
            // Beside the letter
            let ground = CGPoint(x: 5.5, y: ProfileTabAvatar.size / 2)
            let light = try XCTUnwrap(color(at: ground, in: LookPicture.of(image, look: .light)))
            XCTAssertEqual(light.red, 0xFE / 255, accuracy: 0.05)
            XCTAssertEqual(light.blue, 0x6A / 255, accuracy: 0.05)
            let dark = try XCTUnwrap(color(at: ground, in: LookPicture.of(image, look: .dark)))
            XCTAssertEqual(dark.red, 0x74 / 255, accuracy: 0.05)
            XCTAssertEqual(dark.blue, 0xE0 / 255, accuracy: 0.05)
            XCTAssertEqual(LookPicture.of(image, look: .dark).size, image.size)
        }
    }

    /// A wide and a tall picture fill the circle in their own proportions, centred (they were pressed into a square)
    func testAPictureThatIsNoSquareKeepsItsProportions() throws {
        let side = ProfileTabAvatar.size
        XCTAssertEqual(ProfileTabAvatar.filling(CGSize(width: 300, height: 100)), CGRect(x: -side, y: 0, width: 3 * side, height: side))
        XCTAssertEqual(ProfileTabAvatar.filling(CGSize(width: 100, height: 300)), CGRect(x: 0, y: -side, width: side, height: 3 * side))
        XCTAssertEqual(ProfileTabAvatar.filling(CGSize(width: 50, height: 50)), CGRect(x: 0, y: 0, width: side, height: side))

        // Blue ends, a red square in the middle: only the red one is in the circle
        for size in [CGSize(width: 300, height: 100), CGSize(width: 100, height: 300)] {
            let picture = UIGraphicsImageRenderer(size: size).image { context in
                UIColor.blue.setFill()
                context.fill(CGRect(origin: .zero, size: size))
                UIColor.red.setFill()
                context.fill(CGRect(x: (size.width - 100) / 2, y: (size.height - 100) / 2, width: 100, height: 100))
            }
            let round = ProfileTabAvatar.round(picture)
            XCTAssertEqual(round.size, CGSize(width: side, height: side))
            for point in [CGPoint(x: 1.5, y: side / 2), CGPoint(x: side - 1.5, y: side / 2), CGPoint(x: side / 2, y: 1.5), CGPoint(x: side / 2, y: side - 1.5)] {
                let color = try XCTUnwrap(color(at: point, in: round))
                XCTAssertGreaterThan(color.red, 0.9, "\(size) at \(point)")
                XCTAssertLessThan(color.blue, 0.1, "\(size) at \(point)")
            }
        }
    }

    private func color(at point: CGPoint, in image: UIImage) -> (red: CGFloat, blue: CGFloat)? {
        guard let cgImage = image.cgImage else { return nil }
        var pixel = [UInt8](repeating: 0, count: 4)
        let context = CGContext(data: &pixel, width: 1, height: 1, bitsPerComponent: 8, bytesPerRow: 4,
                                space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        let width = CGFloat(cgImage.width), height = CGFloat(cgImage.height)
        context?.draw(cgImage, in: CGRect(x: -point.x * image.scale, y: point.y * image.scale - height + 1, width: width, height: height))
        return (CGFloat(pixel[0]) / 255, CGFloat(pixel[2]) / 255)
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

    /// Who asked the phone for more contrast or less transparency keeps the strong look (Jan 2026-12-27)
    func testTheStrongLookIsForWhoAskedThePhone() {
        XCTAssertEqual(TabBarLook.wanted(increaseContrast: false, reduceTransparency: false), .soft)
        XCTAssertEqual(TabBarLook.wanted(increaseContrast: true, reduceTransparency: false), .strong)
        XCTAssertEqual(TabBarLook.wanted(increaseContrast: false, reduceTransparency: true), .strong)
        XCTAssertEqual(TabBarLook.wanted(increaseContrast: true, reduceTransparency: true), .strong)
    }

    /// The soft look: the selected label is text (4.5:1), its icon a sign (3:1), and the colour is opaque, so what lies
    /// under the bar changes neither
    func testTheSelectedTabIsReadableOnTheSoftMarker() throws {
        let fill = try XCTUnwrap(TabBarLook.soft.markerFill)
        XCTAssertEqual(fill.cgColor.alpha, 1)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.selectedLabel, fill), 4.5)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.selectedIcon.resolvedColor(with: UITraitCollection(accessibilityContrast: .normal)), fill), 3.0)
        XCTAssertLessThan(TabBarLook.soft.plateOpacity, TabBarLook.strong.plateOpacity)
    }

    /// The same in the dark, and the line against the plate it lies on; white on the main colour is AA there
    func testTheDarkBarIsReadable() throws {
        let dark = UITraitCollection(userInterfaceStyle: .dark)
        let marker = try XCTUnwrap(TabBarLook.soft.markerFill).resolvedColor(with: dark), plate = Palette.tabPlate.resolvedColor(with: dark)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.selectedLabel.resolvedColor(with: dark), marker), 4.5)
        XCTAssertGreaterThanOrEqual(contrast(Palette.tabSelected.resolvedColor(with: dark), marker), 3.0)
        XCTAssertGreaterThanOrEqual(contrast(TabBarLook.soft.lineColor.resolvedColor(with: dark), plate), 3.0)
        XCTAssertGreaterThanOrEqual(contrast(TabBarLook.strong.lineColor.resolvedColor(with: dark), plate), 4.5)
        XCTAssertGreaterThanOrEqual(contrast(TabBarStyle.idle.resolvedColor(with: dark), plate), 4.5)
        XCTAssertGreaterThanOrEqual(contrast(Palette.onCoral.resolvedColor(with: dark), Palette.coral.resolvedColor(with: dark)), 4.5)
    }

    /// Jan 2026-12-15 ("2A"): a border around the selected tab, 3:1 against the bar (graphics) even where a black
    /// picture lies under the plate
    func testTheStrongBorderStandsOutFromTheBar() {
        let look = TabBarLook.strong
        let plateOverBlack = UIColor(white: look.plateOpacity, alpha: 1)
        XCTAssertNil(look.markerFill)
        XCTAssertGreaterThanOrEqual(contrast(look.lineColor, .white), 4.5)
        XCTAssertGreaterThanOrEqual(contrast(look.lineColor, plateOverBlack), 3.0)
        XCTAssertGreaterThanOrEqual(contrast(.black, plateOverBlack), 4.5)
    }

    /// On the system's own bar: fails when a new iOS builds it differently (players then see the system's look)
    func testTheLookFindsItsPlaceInTheSystemBar() throws {
        try XCTSkipUnless(TabBarContrast.isAvailable, "The classic bar is unchanged")
        let controller = UITabBarController()
        // An iPad has this bar in a narrow window only (TabsPlace)
        if UIDevice.current.userInterfaceIdiom == .pad { controller.traitOverrides.horizontalSizeClass = .compact }
        controller.viewControllers = ["Home", "Puzzles", "Add", "Community", "Me"].map { title in
            let page = UIViewController()
            page.tabBarItem = UITabBarItem(title: title, image: UIImage(systemName: "circle"), selectedImage: nil)
            return page
        }
        controller.selectedIndex = 1
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        let window = UIWindow(windowScene: scene)
        window.rootViewController = controller
        window.isHidden = false
        defer { window.isHidden = true }

        let contrast = TabBarContrast()
        let placed = expectation(for: NSPredicate { _, _ in
            MainActor.assumeIsolated { contrast.update(controller.tabBar, selectedIndex: controller.selectedIndex) }
        }, evaluatedWith: nil)
        wait(for: [placed], timeout: 10)

        let buttons = TabBarContrast.buttons(in: controller.tabBar)
        let tabs = TabBarContrast.tabFrames(buttons, in: controller.tabBar)
        guard tabs.count == 5 else { return XCTFail("\(tabs.count) tabs") }
        XCTAssertTrue(buttons.allSatisfy { $0.traitCollection.userInterfaceStyle == .light })
        XCTAssertIdentical(contrast.plate, controller.tabBar.subviews.first, "behind the glass")
        XCTAssertTrue(tabs.allSatisfy { contrast.plate.frame.contains($0) })
        let border = contrast.border.convert(contrast.border.bounds, to: controller.tabBar)
        XCTAssertEqual(border.midX, tabs[1].midX, accuracy: 1)
        XCTAssertEqual(border.width, tabs[1].width, accuracy: 1)
        XCTAssertFalse(contrast.border.isUserInteractionEnabled)

        // The colour lies inside the marker, under everything the glass shows: never over the icon and the label
        let marker = try XCTUnwrap(contrast.border.superview)
        XCTAssertTrue(contrast.fill.isDescendant(of: marker))
        XCTAssertIdentical(contrast.fill, contrast.fill.superview?.subviews.first)
        XCTAssertEqual(contrast.fill.convert(contrast.fill.bounds, to: controller.tabBar).midX, tabs[1].midX, accuracy: 1)
        XCTAssertFalse(contrast.fill.isUserInteractionEnabled)

        // Both looks go on the same views and back
        for look in [TabBarLook.strong, .soft] {
            contrast.wear(look)
            // The plain light colour, not the one that follows the look: the glass greys such a view (TabBarContrast.wear)
            XCTAssertEqual(contrast.fill.backgroundColor, look.markerFill?.resolvedColor(with: UITraitCollection(userInterfaceStyle: .light)))
            XCTAssertEqual(contrast.border.layer.borderWidth, look.lineWidth)
            XCTAssertEqual(contrast.plate.backgroundColor?.cgColor.alpha ?? 0, look.plateOpacity, accuracy: 0.01)
        }
    }

    /// Buttons in two rows, or none yet: no plate
    func testABarBuiltDifferentlyGetsNoPlate() {
        let bounds = CGRect(x: 0, y: 0, width: 400, height: 80)
        XCTAssertNil(TabBarContrast.platterFrame(buttons: [], in: bounds))
        XCTAssertNil(TabBarContrast.platterFrame(buttons: [CGRect(x: 10, y: 5, width: 50, height: 20), CGRect(x: 70, y: 40, width: 50, height: 20)], in: bounds))
        XCTAssertEqual(TabBarContrast.platterFrame(buttons: [CGRect(x: 25, y: 4, width: 80, height: 54), CGRect(x: 90, y: 4, width: 80, height: 54)], in: bounds),
                       CGRect(x: 21, y: 0, width: 153, height: 62))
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
