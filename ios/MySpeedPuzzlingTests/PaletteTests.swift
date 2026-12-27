@testable import MySpeedPuzzling
import XCTest

/// The app's own colours live in Palette.swift only, so that a second look needs one file (dark-mode.md)
final class PaletteTests: XCTestCase {
    /// Today's values, written out a second time on purpose: moving them into one file must not change a shade
    @MainActor func testTheLightColoursAreTheOnesThePlayersKnow() {
        let expected: [(UIColor, String)] = [
            (Palette.page, "#FFFFFF"), (Palette.coral, "#FE696A"), (Palette.onCoral, "#FFFFFF"),
            (Palette.barTint, "#FE696A"), (Palette.badge, "#FE696A"), (Palette.tabIdle, "#4B566B"),
            (Palette.tabSelected, "#E5484D"), (Palette.tabSelectedName, "#C22B2F"), (Palette.tabMarker, "#FFEDED"),
            (Palette.tabMarkerLine, "#F2A19E"), (Palette.tabPlate, "#FFFFFF"),
        ]
        for (colour, hex) in expected {
            for style in [UIUserInterfaceStyle.light, .dark] {
                XCTAssertEqual(hexOf(colour.resolvedColor(with: UITraitCollection(userInterfaceStyle: style))), hex)
            }
        }
    }

    private func hexOf(_ colour: UIColor) -> String {
        var (red, green, blue, alpha): (CGFloat, CGFloat, CGFloat, CGFloat) = (0, 0, 0, 0)
        colour.getRed(&red, green: &green, blue: &blue, alpha: &alpha)
        XCTAssertEqual(alpha, 1)
        return String(format: "#%02X%02X%02X", Int((red * 255).rounded()), Int((green * 255).rounded()), Int((blue * 255).rounded()))
    }
}
