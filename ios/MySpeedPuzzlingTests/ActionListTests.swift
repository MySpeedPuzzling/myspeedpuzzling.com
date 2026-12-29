import UIKit
import XCTest
@testable import MySpeedPuzzling

/// The lines the page sends as Apple's menu (ActionListComponent.swift; Android ActionListTest)
final class ActionListTests: XCTestCase {
    private func list(row: String? = "\"Camp Sight\"", _ lines: String...) throws -> ActionList {
        let json = """
        {"title": "Camp Sight", "note": "500 pieces", "picture": null, "row": \(row ?? "null"),
         "button": {"x": 10, "y": 900.5, "width": 44, "height": 44}, "lines": [\(lines.joined(separator: ","))]}
        """
        return try JSONDecoder().decode(ActionList.self, from: Data(json.utf8))
    }

    private func line(_ label: String, group: Int = 0, _ more: String = "") -> String {
        let given = more.isEmpty ? "" : ", " + more
        let defaults = ["note": "null", "spare": "false", "end": "null", "members": "null", "icon": "null", "heading": "null", "chosen": "false", "danger": "false", "off": "false"]
            .filter { !more.contains("\"\($0.key)\"") }.map { "\"\($0.key)\": \($0.value)" }.joined(separator: ",")
        return "{\"label\": \"\(label)\", \"group\": \(group), \(defaults)\(given)}"
    }

    @MainActor func testTheGroupsStayPartedAndTheirHeadingStandsOverThem() throws {
        let menu = try list(line("Add"), line("Edit", group: 1, "\"heading\": \"Moderation\""), line("History", group: 1), line("Delete", group: 2, "\"danger\": true")).menu { _ in }
        let groups = try XCTUnwrap(menu.children as? [UIMenu])

        XCTAssertEqual(menu.title, "Camp Sight")
        XCTAssertEqual(groups.map(\.title), ["", "Moderation", ""])
        XCTAssertEqual(groups.map { $0.children.map(\.title) }, [["Add"], ["Edit", "History"], ["Delete"]])
        XCTAssertTrue(groups.allSatisfy { $0.options.contains(.displayInline) })
        XCTAssertEqual((groups[2].children[0] as? UIAction)?.attributes, .destructive)
    }

    @MainActor func testAListOfThePageItselfHasNoTitleAndTheChosenLineATick() throws {
        let menu = try list(row: nil, line("Newest", "\"chosen\": true"), line("Oldest")).menu { _ in }

        XCTAssertEqual(menu.title, "")
        XCTAssertEqual(menu.children.compactMap { ($0 as? UIAction)?.state }, [.on, .off])
    }

    @MainActor func testWhatApplesMenuHasNoRoomForIsLeftOut() throws {
        let menu = try list(
            line("Offers", "\"end\": \"New\""), line("Suggest a change", "\"note\": \"Wrong data?\", \"spare\": true"), line("Round 1", "\"note\": \"Saturday\"")
        ).menu { _ in }

        XCTAssertEqual(menu.children.map(\.subtitle), [nil, nil, "Saturday"])
    }
}
