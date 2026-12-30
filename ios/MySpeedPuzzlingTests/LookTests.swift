import XCTest
@testable import MySpeedPuzzling

/// The table of dark-mode.md "Which look a screen has". Android's LookTest has the same rows
final class LookTests: XCTestCase {
    private func look(_ page: Look.Page, light: Bool = false, kept: Look.Setting? = .dark, phone: Bool = false) -> Look {
        Look.of(page: page, addressIsLight: light, remembered: kept, phoneIsDark: phone)
    }

    func testTheAddressWinsOverEverything() {
        XCTAssertEqual(look(.loading, light: true), .light)
        XCTAssertEqual(look(.said(.dark, staysLight: false), light: true, phone: true), .light)
    }

    func testAPageThatStaysLightIsLight() {
        XCTAssertEqual(look(.said(.dark, staysLight: true), phone: true), .light)
    }

    func testASilentPageIsLight() {
        XCTAssertEqual(look(.silent, phone: true), .light)
    }

    func testWhileAPageLoadsTheLastSettingHolds() {
        XCTAssertEqual(look(.loading), .dark)
        XCTAssertEqual(look(.loading, kept: .light, phone: true), .light)
        XCTAssertEqual(look(.loading, kept: .auto, phone: true), .dark)
        XCTAssertEqual(look(.loading, kept: nil, phone: true), .light, "never told anything")
    }

    func testThePagesOwnSettingWinsOverTheKeptOne() {
        XCTAssertEqual(look(.said(.light, staysLight: false), phone: true), .light)
        XCTAssertEqual(look(.said(.auto, staysLight: false), phone: false), .light)
        XCTAssertEqual(look(.said(.auto, staysLight: false), kept: .light, phone: true), .dark)
        XCTAssertEqual(look(.said(.dark, staysLight: false), kept: nil), .dark)
    }

    private func kept(_ page: Look.Page, light: Bool = false) -> Look.Setting? {
        Look.remember(page: page, addressIsLight: light, remembered: .dark)
    }

    func testWhatIsRemembered() {
        XCTAssertEqual(kept(.loading), .dark)
        XCTAssertEqual(kept(.said(.auto, staysLight: false)), .auto)
        XCTAssertEqual(kept(.said(.auto, staysLight: true)), .auto, "only this page is light, the choice stands")
        XCTAssertNil(kept(.silent), "closed on the server: the next start is light")
        XCTAssertEqual(kept(.silent, light: true), .dark, "a page light on purpose may be silent")
    }

    func testWhatAPageSays() {
        XCTAssertEqual(Look.said(setting: "auto", page: ""), .said(.auto, staysLight: false))
        XCTAssertEqual(Look.said(setting: "dark", page: "light"), .said(.dark, staysLight: true))
        XCTAssertNil(Look.said(setting: "sepia", page: ""))
        XCTAssertNil(Look.said(setting: nil, page: nil))
    }

    /// Asked itself, when its message did not come. Android's LookTest has the same rows
    func testWhatAPageAnswers() {
        XCTAssertEqual(Look.answered("auto"), .said(.auto, staysLight: false))
        XCTAssertEqual(Look.answered("dark"), .said(.dark, staysLight: false))
        XCTAssertEqual(Look.answered("light"), .said(.light, staysLight: false), "chosen by hand")
        XCTAssertEqual(Look.answered("dark light"), .said(.dark, staysLight: true), "this page never turns")
        XCTAssertEqual(Look.answered("none"), .silent, "closed on the server")
        for nothing in [nil, "", "null", "sepia", "none light", "dark dark", "dark light light", "auto ", 1] as [Any?] {
            XCTAssertNil(Look.answered(nothing), "\(nothing ?? "nil")")
        }
    }

    /// The tab bar's icons: as big as drawn (they came back three times as big), and each look its own drawing
    func testAPictureWithTwoLooksKeepsItsSizeAndBothDrawings() throws {
        let size = CGSize(width: 4, height: 6)
        let picture = LookPicture.bothLooks {
            let dark = UITraitCollection.current.userInterfaceStyle == .dark
            return UIGraphicsImageRenderer(size: size).image { context in
                (dark ? UIColor.white : .black).setFill()
                context.fill(CGRect(origin: .zero, size: size))
            }.withRenderingMode(.alwaysOriginal)
        }
        XCTAssertEqual(picture.size, size)
        XCTAssertEqual(picture.renderingMode, .alwaysOriginal)

        for (style, expected) in [(UIUserInterfaceStyle.light, UInt8(0)), (.dark, 255)] {
            let traits = UITraitCollection { traits in
                traits.userInterfaceStyle = style
                traits.displayScale = picture.scale
            }
            let shown = try XCTUnwrap(picture.imageAsset?.image(with: traits))
            XCTAssertEqual(shown.size, size)
            var pixel = [UInt8](repeating: 7, count: 4)
            let context = try XCTUnwrap(CGContext(
                data: &pixel, width: 1, height: 1, bitsPerComponent: 8, bytesPerRow: 4,
                space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue
            ))
            context.draw(try XCTUnwrap(shown.cgImage), in: CGRect(x: 0, y: 0, width: 1, height: 1))
            XCTAssertEqual(pixel[0], expected)
        }
    }
}
