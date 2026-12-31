import HotwireNative
@testable import MySpeedPuzzling
import XCTest

/// The app's own colours live in Palette.swift only, so that a second look needs one file (dark-mode.md)
final class PaletteTests: XCTestCase {
    /// The light values are written out a second time on purpose: no shade the players know changes by accident
    @MainActor func testEveryColourHasItsLightAndItsDarkValue() {
        let expected: [(name: String, colour: UIColor, light: String, dark: String)] = [
            ("page", Palette.page, "#FFFFFF", "#0F1526"),
            ("menuGround", Palette.menuGround, "#F3F5F9", "#1C243A"),
            ("cardShadow", Palette.cardShadow, "#2B3445", "#000000"),
            ("coral", Palette.coral, "#FE696A", "#7457E0"),
            ("onCoral", Palette.onCoral, "#FFFFFF", "#FFFFFF"),
            ("barTint", Palette.barTint, "#FE696A", "#BCAEFF"),
            ("badge", Palette.badge, "#FE696A", "#D23C40"),
            ("tabIdle", Palette.tabIdle, "#4B566B", "#CDD4E3"),
            ("tabSelected", Palette.tabSelected, "#E5484D", "#DDD5FF"),
            ("tabSelectedName", Palette.tabSelectedName, "#C22B2F", "#FFFFFF"),
            ("tabMarker", Palette.tabMarker, "#FFEDED", "#43388A"),
            ("tabMarkerLine", Palette.tabMarkerLine, "#F2A19E", "#9D8BFF"),
            ("tabPlate", Palette.tabPlate, "#FFFFFF", "#29324C"),
        ]
        for row in expected {
            XCTAssertEqual(Self.hexOf(row.colour.resolvedColor(with: UITraitCollection(userInterfaceStyle: .light))), row.light, row.name)
            XCTAssertEqual(Self.hexOf(row.colour.resolvedColor(with: UITraitCollection(userInterfaceStyle: .dark))), row.dark, row.name)
        }
    }

    /// The page beside the open menu: how dark it gets, and the line that only the dark look has
    func testThePageBesideTheMenuIsDimmedByLook() {
        let light = UITraitCollection(userInterfaceStyle: .light), dark = UITraitCollection(userInterfaceStyle: .dark)
        XCTAssertEqual(Palette.dimming.resolvedColor(with: light).cgColor.alpha, 0.45, accuracy: 0.001)
        XCTAssertEqual(Palette.dimming.resolvedColor(with: dark).cgColor.alpha, 0.5, accuracy: 0.001)
        XCTAssertEqual(Palette.cardEdge.resolvedColor(with: light).cgColor.alpha, 0)
        XCTAssertEqual(Self.hexOf(Palette.cardEdge.resolvedColor(with: dark)), "#4A5676")
    }

    /// The app can turn dark, and says so to the site; whether a page does is the site's switch (LookTests: silent = light)
    @MainActor func testTheDarkLookIsInThisBuild() {
        XCTAssertEqual(Bundle.main.object(forInfoDictionaryKey: "UIUserInterfaceStyle") as? String, "Automatic")
        XCTAssertTrue(Environment.darkLookEnabled)
        let words = Hotwire.config.userAgent.components(separatedBy: CharacterSet(charactersIn: "[]; ,"))
        XCTAssertTrue(words.contains("appearance"))
        XCTAssertTrue(words.contains("appearance-purple"), "the site's dark look is purple only with purple bars")
    }

    /// The system's own windows take the asset catalog's accent. The calendar of a date field paints it under white (the chosen
    /// day, the tick) and also draws the arrow beside the month with it: in the dark `coral` is too dark for the arrow and
    /// `barTint` too light under white (2:1), so it is a purple between them, 3:1 both ways
    func testTheAccentCanBeReadInTheSystemsWindows() throws {
        let accent = try XCTUnwrap(UIColor(named: "AccentColor"))
        let light = UITraitCollection(userInterfaceStyle: .light), dark = UITraitCollection(userInterfaceStyle: .dark)
        XCTAssertEqual(Self.hexOf(accent.resolvedColor(with: light)), "#FE696A")
        XCTAssertEqual(Self.hexOf(accent.resolvedColor(with: dark)), "#8A74F0")
        let purple = accent.resolvedColor(with: dark)
        XCTAssertGreaterThanOrEqual(contrast(purple, .white), 3.5)
        XCTAssertGreaterThanOrEqual(contrast(purple, Palette.menuGround.resolvedColor(with: dark)), 3.5)
    }

    /// Pictures drawn in code are drawn once for each look, whatever the phone says
    func testDrawnPicturesHaveBothLooks() {
        var drawnFor: [UIUserInterfaceStyle] = []
        UITraitCollection(userInterfaceStyle: .dark).performAsCurrent {
            _ = LookPicture.draw {
                drawnFor.append(UITraitCollection.current.userInterfaceStyle)
                return UIImage()
            }
        }
        XCTAssertEqual(drawnFor, [.dark, .light])
    }

    private func contrast(_ one: UIColor, _ other: UIColor) -> CGFloat {
        let light = [one, other].map { colour in
            var (red, green, blue, alpha): (CGFloat, CGFloat, CGFloat, CGFloat) = (0, 0, 0, 0)
            colour.getRed(&red, green: &green, blue: &blue, alpha: &alpha)
            let parts = [red, green, blue].map { $0 <= 0.03928 ? $0 / 12.92 : pow(($0 + 0.055) / 1.055, 2.4) }
            return 0.2126 * parts[0] + 0.7152 * parts[1] + 0.0722 * parts[2]
        }
        return (max(light[0], light[1]) + 0.05) / (min(light[0], light[1]) + 0.05)
    }

    static func hexOf(_ colour: UIColor) -> String {
        var (red, green, blue, alpha): (CGFloat, CGFloat, CGFloat, CGFloat) = (0, 0, 0, 0)
        colour.getRed(&red, green: &green, blue: &blue, alpha: &alpha)
        XCTAssertEqual(alpha, 1)
        return String(format: "#%02X%02X%02X", Int((red * 255).rounded()), Int((green * 255).rounded()), Int((blue * 255).rounded()))
    }
}
