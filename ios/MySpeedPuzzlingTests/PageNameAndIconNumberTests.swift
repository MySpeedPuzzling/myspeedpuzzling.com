import XCTest
@testable import MySpeedPuzzling

@MainActor
final class PageNameAndIconNumberTests: XCTestCase {
    func testTheBarNamesThePageOnlyWhileItsHeadingIsOutOfSight() {
        XCTAssertEqual(PageName.text(.init(name: " Puzzle 1 ", gone: true)), "Puzzle 1")
        XCTAssertNil(PageName.text(.init(name: "Puzzle 1", gone: false)))
        XCTAssertNil(PageName.text(.init(name: "", gone: true)))
        XCTAssertNil(PageName.text(.init(name: nil, gone: nil)))
    }

    /// The page may speak before its buttons come, and after them
    func testTheNameSurvivesTheButtonsComingLater() throws {
        let item = UINavigationItem()
        PageName.show("Puzzle 1", on: item)
        let bar = NavBarItems(data: .init(layout: "no-title", title: "Puzzle 1", searchPlaceholder: nil, buttons: []), title: "Puzzle 1")
        bar.install(on: item)
        let middle = try XCTUnwrap(item.titleView as? BarMiddle)
        XCTAssertEqual(middle.shownName, "Puzzle 1")
        XCTAssertEqual(middle.accessibilityLabel, "Puzzle 1", "said once, by the middle")
        XCTAssertGreaterThan(middle.intrinsicContentSize.width, 40)

        PageName.show(nil, on: item)
        XCTAssertNil(middle.shownName)
    }

    func testTheIconCountsMessagesAndNews() {
        XCTAssertEqual(IconNumber.number(signedIn: true, counts: ["messages": 2, "notifications": 3, "other": 9]), 5)
        XCTAssertEqual(IconNumber.number(signedIn: nil, counts: ["messages": 2]), 2)
        XCTAssertEqual(IconNumber.number(signedIn: false, counts: ["messages": 2]), 0, "signed out: no number")
        XCTAssertNil(IconNumber.number(signedIn: true, counts: [:]), "nobody has said yet")
    }

    /// A push message may have changed the icon while the app was away
    func testAnUnchangedCountIsWrittenAgain() {
        let real = IconNumber.write
        defer { IconNumber.write = real }
        var written: [Int] = []
        IconNumber.write = { written.append($0) }
        IconNumber.heard(signedIn: true)
        written = []
        NavBadgeStore.shared.update(["messages": 1, "notifications": 0])
        NavBadgeStore.shared.update(["messages": 1, "notifications": 0])
        XCTAssertEqual(written, [1, 1])
        NavBadgeStore.shared.update(["messages": 0])
    }
}
