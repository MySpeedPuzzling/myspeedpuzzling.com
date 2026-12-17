import UIKit
import XCTest
@testable import MySpeedPuzzling

/// share-studio.md "What the shell accepts" - Android PictureInboxTest.kt
final class PictureInboxTests: XCTestCase {
    private var root: URL!
    private let jpeg = PictureInboxTests.picture().jpegData(compressionQuality: 0.9)!
    private let png = PictureInboxTests.picture().pngData()!

    override func setUp() {
        root = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString, isDirectory: true)
    }

    override func tearDown() {
        try? FileManager.default.removeItem(at: root)
    }

    private static func picture(_ size: CGSize = CGSize(width: 40, height: 30)) -> UIImage {
        let format = UIGraphicsImageRendererFormat()
        format.scale = 1
        return UIGraphicsImageRenderer(size: size, format: format).image { $0.fill(CGRect(origin: .zero, size: size)) }
    }

    private func part(_ bytes: Data? = nil, batch: String = "b", index: Int = 0, count: Int = 1, type: String = "image/jpeg", part: Int = 0, parts: Int = 1, text: String? = nil) -> PictureInbox.Part {
        .init(batch: batch, index: index, count: count, type: type, part: part, parts: parts, data: text ?? (bytes ?? jpeg).base64EncodedString())
    }

    private var folders: Int { (try? FileManager.default.contentsOfDirectory(atPath: root.path).count) ?? 0 }

    func testPartsBecomeThePicturesInTheirOrderUnderOurOwnNames() async throws {
        let inbox = PictureInbox(root: root)
        let name = "../../evil"
        let first = await inbox.receive(part(jpeg.prefix(10), batch: name, count: 2, parts: 2))
        let early = await inbox.pictures(name)
        XCTAssertNil(early, "not whole yet")
        let second = await inbox.receive(part(jpeg.dropFirst(10), batch: name, count: 2, part: 1, parts: 2))
        let third = await inbox.receive(part(png, batch: name, index: 1, count: 2, type: "image/png"))
        XCTAssertEqual([first, second, third], [true, true, true])

        let received = await inbox.pictures(name)
        let files = try XCTUnwrap(received)
        XCTAssertEqual(files.map(\.lastPathComponent), ["MySpeedPuzzling-1.jpg", "MySpeedPuzzling-2.png"])
        XCTAssertEqual(try files.map { try Data(contentsOf: $0) }, [jpeg, png])
        XCTAssertTrue(files.allSatisfy { $0.standardizedFileURL.path.hasPrefix(root.standardizedFileURL.path + "/") }, "under our own folder")
        let other = await inbox.pictures("other")
        XCTAssertNil(other, "another batch")
    }

    func testWhatIsNoPictureOfThatTypeDropsTheWholeBatch() async {
        let wide = Self.picture(CGSize(width: 8001, height: 1)).pngData()!
        let refused: [String: PictureInbox.Part] = [
            "other bytes": part(Data("<html>".utf8)),
            "cut off": part(jpeg.prefix(20)),
            "another type than it says": part(png),
            "a type we do not take": part(type: "image/svg+xml"),
            "too wide": part(wide, type: "image/png"),
            "too many": part(count: 11),
            "none": part(count: 0),
            "the second first": part(index: 1, count: 2),
            "before the first": part(index: -1),
            "a later part first": part(part: 1, parts: 2),
            "beyond the end": part(parts: 0),
            "no name": part(batch: ""),
            "a long name": part(batch: String(repeating: "x", count: 65)),
            "no base64": part(text: "***"),
            "nothing": part(text: ""),
            "too much at once": part(text: String(repeating: "A", count: PictureInbox.maxPart + 4)),
        ]
        for (why, wrong) in refused {
            let inbox = PictureInbox(root: root)
            let taken = await inbox.receive(wrong)
            let left = await inbox.pictures(wrong.batch)
            XCTAssertFalse(taken, why)
            XCTAssertNil(left, why)
            XCTAssertEqual(folders, 0, why)
        }

        let inbox = PictureInbox(root: root)
        let first = await inbox.receive(part(count: 2))
        let again = await inbox.receive(part(count: 2))
        let rest = await inbox.receive(part(index: 1, count: 2))
        XCTAssertEqual([first, again, rest], [true, false, false], "sent twice: dropped, and the rest of it too")
        XCTAssertEqual(folders, 0)
    }

    func testAPictureAndABatchHaveTheirSize() async {
        let piece = Data(count: 1024 * 1024)
        // A valid picture with bytes after its end, so a whole one counts
        var start = jpeg
        start.append(Data(count: piece.count - jpeg.count))
        let one = PictureInbox(root: root)
        for number in 0..<8 {
            let taken = await one.receive(part(number == 0 ? start : piece, part: number, parts: 9))
            XCTAssertTrue(taken)
        }
        let ninth = await one.receive(part(piece, part: 8, parts: 9))
        XCTAssertFalse(ninth, "9 MB")

        let many = PictureInbox(root: root)
        for index in 0..<5 {
            for number in 0..<8 {
                let taken = await many.receive(part(number == 0 ? start : piece, index: index, count: 6, part: number, parts: 8))
                XCTAssertTrue(taken, "\(index) \(number)")
            }
        }
        let more = await many.receive(part(start, index: 5, count: 6, part: 0, parts: 8))
        XCTAssertFalse(more, "more than 40 MB together")
        XCTAssertEqual(folders, 0)
    }

    func testOldPicturesGoWithTheNextBatchButNotTheOnesJustShared() async throws {
        _ = await PictureInbox(root: root).receive(part())
        _ = await PictureInbox(root: root).receive(part())
        XCTAssertEqual(folders, 2, "the app that took it may still be reading")
        let later = Date().addingTimeInterval(2 * 60 * 60)
        _ = await PictureInbox(root: root, now: { later }).receive(part())
        XCTAssertEqual(folders, 1)
    }

    func testWhatTheShareWindowSays() {
        XCTAssertEqual(PictureShare.outcome(completed: true, chosen: true), "completed")
        XCTAssertEqual(PictureShare.outcome(completed: false, chosen: false), "cancelled")
        XCTAssertNil(PictureShare.outcome(completed: false, chosen: true), "an app was left again: the window may still be there")
    }

    func testInstagramGetsTheTwoLayersAndTheAppId() {
        XCTAssertEqual(InstagramStory.url(appId: "123")?.absoluteString, "instagram-stories://share?source_application=123")
        for wrong in ["", "1 2", "abc", "1&x=2", "١٢٣", String(repeating: "1", count: 33)] {
            XCTAssertNil(InstagramStory.url(appId: wrong), wrong)
        }
        XCTAssertEqual(Set(InstagramStory.pasteboardItem(ground: jpeg, sticker: png).keys), ["com.instagram.sharedSticker.backgroundImage", "com.instagram.sharedSticker.stickerImage"])
        XCTAssertEqual(Array(InstagramStory.pasteboardItem(ground: jpeg, sticker: nil).keys), ["com.instagram.sharedSticker.backgroundImage"])
        XCTAssertEqual(Bundle.main.object(forInfoDictionaryKey: "LSApplicationQueriesSchemes") as? [String], ["instagram-stories"])
    }
}
