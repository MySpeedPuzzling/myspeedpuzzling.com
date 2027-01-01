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

    /// "Grande salle B14" pushed the time to the round off the card: both are whole, the big letters and the label give way
    func testALongTableLeavesTheTimeItsRoom() {
        // Both fit: nothing shrinks
        XCTAssertTrue(LiveCardSides.share(317, big: 40, small: 110, smallAtLeast: 30) == (40, 110))
        // The label gives way first
        XCTAssertTrue(LiveCardSides.share(317, big: 190, small: 140, smallAtLeast: 30) == (190, 127))
        for room: CGFloat in [254, 317, 372] {
            let (big, small) = LiveCardSides.share(room, big: 300, small: 220, smallAtLeast: 50)
            XCTAssertLessThanOrEqual(big + small, room + 0.01)
            XCTAssertGreaterThanOrEqual(big, 300 * WholeValue.least - 0.01, "the table is whole")
            XCTAssertGreaterThanOrEqual(small, 50, "the time is whole")
        }
        let table = UIHostingController(rootView: WholeValue { Text(verbatim: "Grande salle B14").font(.system(size: 36)).lineLimit(1).minimumScaleFactor(0.6) })
        let ideal = table.sizeThatFits(in: CGSize(width: 1000, height: 100)).width
        XCTAssertGreaterThan(table.sizeThatFits(in: CGSize(width: 20, height: 100)).width, ideal * 0.6)
    }

    /// The usual letters, the largest of them, and the largest the card follows
    private static let sizes: [DynamicTypeSize] = [.large, .xxxLarge, .accessibility2]

    private func round(table: String, title: String = "River City Puzzle Cup", begins: String = "Round 2 starts in", button: String = "Find my table") throws -> LiveCard {
        let soon = (Date().timeIntervalSince1970 + 750).rounded() * 1000
        return try LiveCardTests.card(changing: [
            "kind": "round", "title": title, "left": ["label": "Your table", "text": table], "right": ["label": begins, "clock": ["mode": "down", "atMs": soon]],
            "progress": NSNull(), "note": "Pairs, 90 minutes", "button": button,
        ])
    }

    /// The time ran out over the card's right edge: nothing is drawn in its margin
    func testNothingRunsOverTheEdge() throws {
        let long = "Championnat de puzzle de vitesse de la Rivière"
        for (table, title) in [("14", "River City Puzzle Cup"), ("Grande salle B14", "River City Puzzle Cup"), ("Grande salle B14", long)] {
            let card = try round(table: table, title: title, begins: "La manche 2 commence dans", button: "Trouver ma table")
            for size in Self.sizes {
                for width: CGFloat in [296, 359, 414] {
                    let picture = try picture(of: card, in: .dark, width: width, size: size)
                    XCTAssertEqual(try Set(pixels(of: picture, in: CGRect(x: width - 12, y: 0, width: 12, height: picture.size.height))).count, 1, "\(table), \(title), \(size), \(width)")
                }
            }
        }
    }

    /// Beside the title in the narrowest card, at the largest letters: "Trouver ma…" was all there was
    func testTheButtonIsWholeBesideTheTitle() {
        for words in ["Trouver ma table", "Meinen Tisch finden", "Fortsetzen"] {
            let size = UIFontMetrics(forTextStyle: .subheadline).scaledValue(for: 15, compatibleWith: UITraitCollection(preferredContentSizeCategory: .accessibilityLarge))
            let button = UIHostingController(rootView: WholeValue { Text(verbatim: words).font(.system(size: size, weight: .semibold)).lineLimit(1).minimumScaleFactor(0.6) })
            let ideal = button.sizeThatFits(in: CGSize(width: 2000, height: 100)).width
            let least = button.sizeThatFits(in: CGSize(width: 1, height: 100)).width
            XCTAssertGreaterThan(least, ideal * 0.6, words)
            // The card's margins, our mark, the gaps and the button's own margins
            XCTAssertLessThan(least, 296 - 32 - 22 - 16 - 28, words)
        }
    }

    /// Shrunk to the smallest width the card gives them, they fit without a "…"
    func testWhatIsReadWholeFits() throws {
        let rounded = { (size: CGFloat) in UIFont(descriptor: try XCTUnwrap(UIFont.systemFont(ofSize: size, weight: .semibold).fontDescriptor.withDesign(.rounded)), size: size) }
        let plain = { (size: CGFloat) in UIFont.systemFont(ofSize: size, weight: .semibold) }
        for (words, size, font) in [
            ("Trouver ma table", 15, plain), ("Trouver ma table", 24, plain), ("Meinen Tisch finden", 24, plain), ("Otevřít", 24, plain), ("続ける", 24, plain),
            ("Grande salle B14", 36, rounded), ("Grande salle B14", 57, rounded), ("12:30", 18, rounded), ("1:16:44", 57, rounded),
        ] as [(String, CGFloat, (CGFloat) throws -> UIFont)] {
            let usual = (words as NSString).size(withAttributes: [.font: try font(size)]).width
            let small = (words as NSString).size(withAttributes: [.font: try font(size * 0.6)]).width
            XCTAssertLessThan(small, usual * WholeValue.least, "\(words) \(size)")
        }
    }

    /// Where both sides fit, they stand as in the plain row they were in before
    func testShortNamesAreDrawnAsTheyWere() throws {
        for (big, small) in [("14", "12:30"), ("A 14", "12 of 60"), ("1:16:44", "1:21:05")] {
            for size in Self.sizes {
                let left = sample(big, size: 36), right = sample(small, size: 18)
                let before = HStack(alignment: .lastTextBaseline, spacing: 10) { left.layoutPriority(1); Spacer(minLength: 0); right }
                let now = LiveCardSides { left; right }
                XCTAssertEqual(try drawn(now, size: size).pngData(), try drawn(before, size: size).pngData(), "\(big) \(size)")
            }
        }
    }

    private func sample(_ words: String, size: CGFloat) -> some View {
        VStack(spacing: 0) {
            Text(verbatim: "Label").font(.system(size: 13))
            Text(verbatim: words).font(.system(size: size, weight: .semibold, design: .rounded)).lineLimit(1).minimumScaleFactor(0.6)
        }
    }

    private func drawn(_ view: some View, size: DynamicTypeSize) throws -> UIImage {
        try XCTUnwrap(ImageRenderer(content: view.frame(width: 327).background(.white).environment(\.dynamicTypeSize, size)).uiImage)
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

    private func picture(of card: LiveCard, in look: ColorScheme, width: CGFloat = 359, size: DynamicTypeSize = .large) throws -> UIImage {
        try XCTUnwrap(ImageRenderer(content: LiveCardLockScreen(card: card).frame(width: width).environment(\.colorScheme, look).environment(\.dynamicTypeSize, size)).uiImage)
    }

    private func pixels(of picture: UIImage, in rect: CGRect) throws -> [UInt32] {
        let image = try XCTUnwrap(picture.cgImage?.cropping(to: rect))
        var pixels = [UInt32](repeating: 0, count: image.width * image.height)
        let context = CGContext(data: &pixels, width: image.width, height: image.height, bitsPerComponent: 8, bytesPerRow: image.width * 4,
                                space: CGColorSpace(name: CGColorSpace.sRGB)!, bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        try XCTUnwrap(context).draw(image, in: CGRect(x: 0, y: 0, width: image.width, height: image.height))
        return pixels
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
