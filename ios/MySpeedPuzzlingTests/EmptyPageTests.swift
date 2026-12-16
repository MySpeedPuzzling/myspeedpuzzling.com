import WebKit
import XCTest
@testable import MySpeedPuzzling

/// A loaded page with nothing in it (EmptyPage.swift)
@MainActor
final class EmptyPageTests: XCTestCase {
    func testOnlyAPageWithNothingInsideIsEmpty() async throws {
        for (body, empty) in [
            ("", true), ("<div class=\"page\">\n</div><script>var a = 1</script>", true),
            ("<p>No results</p>", false), ("<img alt=\"\">", false), ("<form><input></form>", false), ("<canvas></canvas>", false),
        ] {
            let webView = WKWebView(frame: CGRect(x: 0, y: 0, width: 300, height: 600))
            webView.loadHTMLString("<html><body>\(body)</body></html>", baseURL: nil)
            while webView.isLoading { try await Task.sleep(for: .milliseconds(50)) }
            let answer = try await webView.evaluateJavaScript(EmptyPage.script) as? Bool
            XCTAssertEqual(answer, empty, body)
        }
    }

    func testTheKind() {
        XCTAssertEqual(EmptyPage.kind(answer: nil), .noAnswer)
        XCTAssertEqual(EmptyPage.kind(answer: true), .nothingInside)
        XCTAssertNil(EmptyPage.kind(answer: false))
    }

    func testAPageIsLoadedAgainOnceUntilItWasSeenFine() throws {
        var memory = EmptyPage.Memory()
        let hub = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com/en/hub"))
        let puzzles = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com/en/puzzle"))
        XCTAssertFalse(memory.loadsAgain(hub, .noAnswer))
        XCTAssertTrue(memory.loadsAgain(hub, .nothingInside))
        XCTAssertFalse(memory.loadsAgain(hub, .nothingInside), "never in a loop")
        XCTAssertTrue(memory.loadsAgain(puzzles, .nothingInside), "every empty tab")
        memory.seenFine(hub)
        XCTAssertTrue(memory.loadsAgain(hub, .nothingInside))
    }

    func testOneReportOfEachKindAnHour() {
        var memory = EmptyPage.Memory()
        let now = Date()
        XCTAssertTrue(memory.reports(.nothingInside, now: now))
        XCTAssertFalse(memory.reports(.nothingInside, now: now.addingTimeInterval(3599)))
        XCTAssertTrue(memory.reports(.noAnswer, now: now))
        XCTAssertTrue(memory.reports(.nothingInside, now: now.addingTimeInterval(3601)))
    }
}
