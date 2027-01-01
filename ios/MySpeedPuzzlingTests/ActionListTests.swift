import HotwireNative
import UIKit
import WebKit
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

    /// The word by which the page gives its lists to the app in a wide window too. An iPhone's user agent stays as it is
    @MainActor func testOnlyAnIPadAsksForTheListsOfAWideWindow() {
        let words = Hotwire.config.userAgent.components(separatedBy: CharacterSet(charactersIn: "[]; ,"))
        XCTAssertTrue(words.contains("action-list"))
        XCTAssertEqual(words.contains("action-list-wide"), UIDevice.current.userInterfaceIdiom == .pad)
        XCTAssertFalse(WideActionListCapability.isNeeded(on: .phone))
    }

    /// The window got another size while the menu was open: it goes, the page hears once that nothing was chosen, and nothing of
    /// ours stays over its button
    @MainActor func testTheMenuGoesWithTheSizeOfTheWindow() async throws {
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        let window = UIWindow(windowScene: scene)
        let root = RootController(content: UITabBarController())
        let web = WKWebView(frame: scene.screen.bounds)
        window.rootViewController = root
        window.makeKeyAndVisible()
        root.view.addSubview(web)
        window.layoutIfNeeded()
        defer { window.isHidden = true }
        let list = try JSONDecoder().decode(ActionList.self, from: Data("""
        {"title": "", "row": null, "button": {"x": 200, "y": 200, "width": 44, "height": 44}, "lines": [\(line("Add")), \(line("Edit"))]}
        """.utf8))

        var answers: [Int?] = []
        ActionListButton.open(list, in: web) { answers.append($0) }
        let button = try XCTUnwrap(ActionListButton.shown)
        XCTAssertEqual(button.frame, CGRect(x: 200, y: 200, width: 44, height: 44), "at the page's button")
        try await Task.sleep(for: .seconds(1))
        XCTAssertTrue(button.isMenuOpen)
        XCTAssertEqual(answers.count, 0)

        window.frame.size.width -= 40
        window.layoutIfNeeded()
        for _ in 0..<50 where answers.isEmpty { try await Task.sleep(for: .milliseconds(100)) }
        XCTAssertEqual(answers, [nil])
        XCTAssertNil(button.superview)
        ActionListButton.windowChanged()
        XCTAssertEqual(answers.count, 1)
    }
}
