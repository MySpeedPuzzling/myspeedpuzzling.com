import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// A link to another tab's start URL switches to that tab (TabLinks.swift; Android TabLinksTest)
final class TabLinksTests: XCTestCase {
    private let base = URL(string: "https://myspeedpuzzling.com")!
    private let tabs = ["home", "puzzles", "add", "community", "profile"]

    private func tab(_ url: String, advance: Bool = true, from: String = "home") -> String? {
        TabLinks.tabToSwitchTo(
            url: URL(string: url)!,
            isAdvance: advance,
            fromStart: base.appendingPathComponent("native/tab/\(from)"),
            tabs: tabs,
            baseURL: base
        )
    }

    func testALinkToAnotherTabsStartUrlSwitchesToThatTab() {
        // The guest Home's "Browse puzzles without an account" (native/welcome.html.twig)
        XCTAssertEqual(tab("https://myspeedpuzzling.com/native/tab/puzzles"), "puzzles")
        XCTAssertEqual(tab("https://myspeedpuzzling.com/native/tab/profile", from: "puzzles"), "profile")
    }

    func testEverythingElseIsAnOrdinaryVisit() {
        // The tab's own start URL, a start-over's replace, a page, a query, an unknown tab, another site or scheme
        XCTAssertNil(tab("https://myspeedpuzzling.com/native/tab/home"))
        XCTAssertNil(tab("https://myspeedpuzzling.com/native/tab/puzzles", advance: false))
        XCTAssertNil(tab("https://myspeedpuzzling.com/en/puzzle"))
        XCTAssertNil(tab("https://myspeedpuzzling.com/native/tab/puzzles?x=1"))
        XCTAssertNil(tab("https://myspeedpuzzling.com/native/tab/settings"))
        XCTAssertNil(tab("https://myspeedpuzzling.com/native/tab/puzzles/more"))
        XCTAssertNil(tab("https://example.com/native/tab/puzzles"))
        XCTAssertNil(tab("http://myspeedpuzzling.com/native/tab/puzzles"))
    }

    func testTheAppsTabsAreTheStartUrlsTheServerAnswers() {
        XCTAssertEqual(HotwireTab.all.map(\.url.lastPathComponent), tabs)
        XCTAssertEqual(TabLinksCapability.name, "tab-links")
    }
}
