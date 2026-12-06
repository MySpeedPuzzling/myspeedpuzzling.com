import XCTest

/// A tab loaded in the background (TabPreload) is marked: its page's reports do not count until a load starts there in
/// front (TabStartOver.counts, #594). Pull to refresh on it is such a load - the walk the shell's log (`report tab=…
/// hiddenMark=…`) is read from: pull to refresh on the preloaded Puzzles tab, then Home tapped before Puzzles' page
/// reports. Locally against a running site: `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/HiddenLoadMarkWalkTests test`
final class HiddenLoadMarkWalkTests: XCTestCase {
    func testPullToRefreshOnAPreloadedTab() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        let app = XCUIApplication()
        app.launch()
        XCTAssertTrue(app.webViews.links.firstMatch.waitForExistence(timeout: 60))
        // The preload (Puzzles at 1 s) has run
        sleep(6)

        app.tabBars.buttons["Puzzles"].tap()
        let page = app.webViews.firstMatch
        XCTAssertTrue(page.waitForExistence(timeout: 30))
        sleep(2)
        page.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.25))
            .press(forDuration: 0.05, thenDragTo: page.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.85)))
        app.tabBars.buttons["Home"].tap()
        sleep(6)
    }
}
