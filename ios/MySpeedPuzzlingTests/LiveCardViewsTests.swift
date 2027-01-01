@testable import MySpeedPuzzling
import SwiftUI
import XCTest

/// iOS cuts a lock screen card off above 160 points: every moment, language and text size stays under it
@MainActor
final class LiveCardViewsTests: XCTestCase {
    private func moments() throws -> [String: LiveCard] {
        let german = "Paare, mit einer Partnerin mit einem sehr langen Namen. 500 Teile, 90 Minuten"
        return [
            "running": try LiveCardTests.card(),
            "stopped": try LiveCardTests.card(changing: ["left": ["label": "Pausiert", "text": "1:16:44"], "progress": NSNull(), "button": "Fortsetzen", "action": "continue"]),
            "long name, no best time": try LiveCardTests.card(changing: ["title": String(repeating: "Herbstmarkt ", count: 10), "right": NSNull(), "progress": NSNull()]),
            "everything": try LiveCardTests.card(changing: [
                "kind": "round", "title": "Deutsche Speedpuzzle-Meisterschaft, Runde 2",
                "left": ["label": "Verbleibende Zeit", "clock": ["mode": "down", "atMs": 1_798_700_000_000]],
                "right": ["label": "Runde 2 beginnt in", "text": "12 von 60"], "note": german, "button": "Meinen Tisch finden",
            ]),
            "japanese": try LiveCardTests.card(changing: [
                "title": "秋の市場、1000ピース", "left": ["label": "計測中", "clock": ["mode": "up", "atMs": 1_798_700_000_000]],
                "right": ["label": "自己ベスト", "text": "1:21:05"], "note": "ペア部門、500ピース、制限時間90分", "button": "続ける",
            ]),
        ]
    }

    private func height(_ card: LiveCard, width: CGFloat, size: DynamicTypeSize) -> CGFloat {
        UIHostingController(rootView: LiveCardLockScreen(card: card).environment(\.dynamicTypeSize, size))
            .sizeThatFits(in: CGSize(width: width, height: .greatestFiniteMagnitude)).height
    }

    func testNoCardIsCutOff() throws {
        for (name, card) in try moments() {
            for size in DynamicTypeSize.allCases {
                for width: CGFloat in [296, 359, 414] {
                    let height = height(card, width: width, size: size)
                    XCTAssertLessThanOrEqual(height, liveCardMaxHeight, "\(name) \(size) \(width)")
                    XCTAssertGreaterThan(height, 60, "\(name) \(size) \(width)")
                }
            }
        }
    }

    /// The approved look, with the wide button, is what a person with the usual text size gets
    func testTheUsualSizeKeepsTheWideButton() throws {
        let running = try LiveCardTests.card()
        let waiting = try LiveCardTests.card(changing: ["note": "Pairs, with Petra. 500 pieces, 90 minutes", "progress": NSNull()])
        for card in [running, waiting] {
            let withoutButton = try LiveCardTests.card(changing: ["button": NSNull(), "note": card.note ?? NSNull(), "progress": card.note == nil ? ["fromMs": 1, "toMs": 2] : NSNull()])
            // A button beside the title takes less than that
            XCTAssertGreaterThan(height(card, width: 359, size: .large), height(withoutButton, width: 359, size: .large) + 25)
        }
    }

    func testItsColoursAreTheAppsOwn() {
        let dark = UITraitCollection(userInterfaceStyle: .dark)
        XCTAssertEqual(PaletteTests.hexOf(UIColor(LiveCardLook.button)), PaletteTests.hexOf(Palette.coral.resolvedColor(with: dark)))
        XCTAssertEqual(PaletteTests.hexOf(UIColor(LiveCardLook.ground)), PaletteTests.hexOf(Palette.menuGround.resolvedColor(with: dark)))
        XCTAssertEqual(PaletteTests.hexOf(UIColor(LiveCardLook.bar)), PaletteTests.hexOf(Palette.tabMarkerLine.resolvedColor(with: dark)))
    }

    /// iOS draws a card anew with every change, in a look we do not choose: every moment, a round's too, is the same picture in both,
    /// and its ground is in the picture, not only named to iOS
    func testACardIsTheSameInBothLooks() throws {
        for (name, card) in try moments() {
            var light = try picture(of: card, in: .light), dark = try picture(of: card, in: .dark)
            // A clock that went on by a second between the two: the pair once more
            for _ in 0..<5 where light.pngData() != dark.pngData() {
                light = try picture(of: card, in: .light)
                dark = try picture(of: card, in: .dark)
            }
            XCTAssertEqual(light.pngData(), dark.pngData(), name)
            XCTAssertEqual(try corner(of: light), [0x1C, 0x24, 0x3A, 0xFF], name)
        }
    }

    private func picture(of card: LiveCard, in look: ColorScheme) throws -> UIImage {
        try XCTUnwrap(ImageRenderer(content: LiveCardLockScreen(card: card).frame(width: 359).environment(\.colorScheme, look)).uiImage)
    }

    private func corner(of picture: UIImage) throws -> [UInt8] {
        let image = try XCTUnwrap(picture.cgImage?.cropping(to: CGRect(x: 2, y: 2, width: 1, height: 1)))
        var pixel = [UInt8](repeating: 0, count: 4)
        let context = CGContext(data: &pixel, width: 1, height: 1, bitsPerComponent: 8, bytesPerRow: 4, space: CGColorSpace(name: CGColorSpace.sRGB)!,
                                bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        try XCTUnwrap(context).draw(image, in: CGRect(x: 0, y: 0, width: 1, height: 1))
        return pixel
    }
}
