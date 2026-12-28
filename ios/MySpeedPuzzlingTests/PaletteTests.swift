import HotwireNative
@testable import MySpeedPuzzling
import XCTest

/// The app's own colours live in Palette.swift only, so that a second look needs one file (dark-mode.md)
final class PaletteTests: XCTestCase {
    /// The light values are written out a second time on purpose: no shade the players know changes by accident
    @MainActor func testEveryColourHasItsLightAndItsDarkValue() {
        let expected: [(name: String, colour: UIColor, light: String, dark: String)] = [
            ("page", Palette.page, "#FFFFFF", "#0F1526"),
            ("menuGround", Palette.menuGround, "#F3F5F9", "#0B1020"),
            ("coral", Palette.coral, "#FE696A", "#FE696A"),
            ("onCoral", Palette.onCoral, "#FFFFFF", "#FFFFFF"),
            ("barTint", Palette.barTint, "#FE696A", "#FF8A8B"),
            ("badge", Palette.badge, "#FE696A", "#FE696A"),
            ("tabIdle", Palette.tabIdle, "#4B566B", "#CDD4E3"),
            ("tabSelected", Palette.tabSelected, "#E5484D", "#EE5253"),
            ("tabSelectedName", Palette.tabSelectedName, "#C22B2F", "#FF8A8B"),
            ("tabMarker", Palette.tabMarker, "#FFEDED", "#472A3B"),
            ("tabMarkerLine", Palette.tabMarkerLine, "#F2A19E", "#C4626B"),
            ("tabPlate", Palette.tabPlate, "#FFFFFF", "#29324C"),
        ]
        for row in expected {
            XCTAssertEqual(hexOf(row.colour.resolvedColor(with: UITraitCollection(userInterfaceStyle: .light))), row.light, row.name)
            XCTAssertEqual(hexOf(row.colour.resolvedColor(with: UITraitCollection(userInterfaceStyle: .dark))), row.dark, row.name)
        }
    }

    /// The app can turn dark, and says so to the site; whether a page does is the site's switch (LookTests: silent = light)
    @MainActor func testTheDarkLookIsInThisBuild() {
        XCTAssertEqual(Bundle.main.object(forInfoDictionaryKey: "UIUserInterfaceStyle") as? String, "Automatic")
        XCTAssertTrue(Environment.darkLookEnabled)
        XCTAssertTrue(Hotwire.config.userAgent.contains("appearance"))
    }

    /// Pictures drawn in code stay light with the look off, whatever the phone says
    func testDrawnPicturesAreLightWithTheLookOff() {
        var drawnFor: [UIUserInterfaceStyle] = []
        UITraitCollection(userInterfaceStyle: .dark).performAsCurrent {
            _ = LookPicture.draw {
                drawnFor.append(UITraitCollection.current.userInterfaceStyle)
                return UIImage()
            }
        }
        XCTAssertEqual(drawnFor, [.light])
    }

    private func hexOf(_ colour: UIColor) -> String {
        var (red, green, blue, alpha): (CGFloat, CGFloat, CGFloat, CGFloat) = (0, 0, 0, 0)
        colour.getRed(&red, green: &green, blue: &blue, alpha: &alpha)
        XCTAssertEqual(alpha, 1)
        return String(format: "#%02X%02X%02X", Int((red * 255).rounded()), Int((green * 255).rounded()), Int((blue * 255).rounded()))
    }
}
