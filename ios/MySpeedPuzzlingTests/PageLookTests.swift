import HotwireNative
@testable import MySpeedPuzzling
import XCTest

/// A page whose message did not come is asked itself (PageLook.ask, dark-mode.md "A page that says nothing is asked")
@MainActor
final class PageLookTests: XCTestCase {
    private var before: Look.Setting?
    private var answer: (@MainActor (Any?) -> Void)?
    private var asked = 0
    private var screen: Screen!

    override func setUp() async throws {
        try XCTSkipUnless(Environment.darkLookEnabled)
        before = Appearance.shared.setting
        screen = Screen(url: Environment.baseURL.appendingPathComponent("en/compare"))
        // The page has changed its address since: its message was dropped
        lies(at: URL(string: "?kind=pairs", relativeTo: Environment.baseURL.appendingPathComponent("en/compare"))!.absoluteURL)
        screen.pageLook.said(.said(.dark, staysLight: false))
        screen.pageLook.loadStarted()
    }

    override func tearDown() async throws {
        screen?.pageLook.said(.said(before ?? .auto, staysLight: false))
    }

    func testAPageWithTheWordInItsHtmlIsWhatItSays() {
        screen.pageLook.ask()
        XCTAssertEqual(screen.pageLook.look, .dark, "until the answer nothing turns")
        answer?("dark")
        XCTAssertEqual(screen.pageLook.page, .said(.dark, staysLight: false))
        answer?("light")
        XCTAssertEqual(screen.pageLook.look, .light, "chosen by hand on a dark phone")
    }

    func testAPageWithoutTheWordIsLight() {
        screen.pageLook.ask()
        answer?("none")
        XCTAssertEqual(screen.pageLook.page, .silent)
        XCTAssertNil(Appearance.shared.setting)
    }

    func testWithoutAUsableAnswerNothingTurns() {
        screen.pageLook.ask()
        answer?(nil)
        answer?("sepia")
        XCTAssertEqual(screen.pageLook.look, .dark)
        XCTAssertEqual(Appearance.shared.setting, .dark)
    }

    func testTheMessageWinsOverAnAnswerOnItsWay() {
        screen.pageLook.ask()
        screen.pageLook.said(.said(.dark, staysLight: false))
        answer?("none")
        XCTAssertEqual(screen.pageLook.look, .dark)
        screen.pageLook.ask()
        XCTAssertEqual(asked, 1, "heard: no need to ask")
    }

    func testAnAnswerToAnEarlierLoadCountsNoMore() {
        screen.pageLook.ask()
        screen.pageLook.loadStarted()
        answer?("none")
        XCTAssertEqual(screen.pageLook.look, .dark)
    }

    func testAnAnswerOfThePageThatCameAfterCountsNotForThisOne() {
        screen.pageLook.ask()
        lies(at: Environment.baseURL.appendingPathComponent("en/hub"))
        answer?("none")
        screen.pageLook.pageToAsk = { nil }
        answer?("none")
        XCTAssertEqual(screen.pageLook.look, .dark)
    }

    func testOnlyAPageOfOursIsAsked() {
        lies(at: URL(string: "https://elsewhere.example/en/compare")!)
        screen.pageLook.ask()
        lies(at: nil)
        screen.pageLook.ask()
        XCTAssertEqual(asked, 0)
        XCTAssertEqual(screen.pageLook.look, .dark)
    }

    private func lies(at url: URL?) {
        screen.pageLook.pageToAsk = { [unowned self] in
            PageLook.AskedPage(url: url) { self.asked += 1; self.answer = $0 }
        }
    }

    private final class Screen: HotwireWebViewController, HasPageLook {
        private(set) lazy var pageLook = PageLook(self)
    }
}
