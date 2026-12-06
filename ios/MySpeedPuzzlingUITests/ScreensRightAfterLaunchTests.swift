import XCTest

/// A screen the tab bar presents right after the launch stays up (F19b): the tab preload (TabPreload, 1.0 / 1.6 / 2.2 s
/// after the first page) used to route the hidden tabs' first pages, and Hotwire's route dismisses whatever is
/// presented - the search screen, the ☰ sheet - closed by itself. Needs the site, so CI (no server) skips it; locally
/// against a running site: `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/ScreensRightAfterLaunchTests test`
final class ScreensRightAfterLaunchTests: XCTestCase {
    private var app: XCUIApplication!

    override func setUpWithError() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        continueAfterFailure = false
        app = XCUIApplication()
        app.launch()
    }

    func testSearchOpenedAtOnceStaysOpen() {
        tapAsSoonAsShown(app.navigationBars.buttons["Search"].firstMatch)
        XCTAssertTrue(app.searchFields.firstMatch.waitForExistence(timeout: 5))

        // Past the last preload (2.2 s after the first page) and its wait
        sleep(5)
        XCTAssertTrue(app.searchFields.firstMatch.exists, "the search screen stays open")
    }

    /// The preloads held while the search was open run once it is closed: Community's page is there at once when tapped
    func testHeldPreloadRunsOnceTheSearchIsClosed() {
        tapAsSoonAsShown(app.navigationBars.buttons["Search"].firstMatch)
        XCTAssertTrue(app.searchFields.firstMatch.waitForExistence(timeout: 5))
        sleep(4)
        let close = app.navigationBars.buttons.matching(NSPredicate(format: "label IN {'Close', 'Cancel'}")).firstMatch
        XCTAssertTrue(close.waitForExistence(timeout: 5))
        close.tap()
        XCTAssertTrue(app.searchFields.firstMatch.waitForNonExistence(timeout: 3))

        // Community (1.6 s) and Me (2.2 s) were held; checked every 0.5 s, then loaded hidden
        sleep(4)
        app.tabBars.buttons["Community"].tap()
        XCTAssertTrue(app.webViews.links.firstMatch.waitForExistence(timeout: 1), "Community was loaded in the background")
    }

    func testMenuSheetOpenedAtOnceStaysOpen() {
        // ☰ = "More" for VoiceOver (native_chrome.more.title)
        tapAsSoonAsShown(app.navigationBars.buttons["More"].firstMatch)
        // The sheet's own section heading (native_menu, English simulator)
        let sheet = app.webViews.staticTexts["Explore"].firstMatch
        XCTAssertTrue(sheet.waitForExistence(timeout: 10))

        sleep(5)
        XCTAssertTrue(sheet.exists, "the menu sheet stays open")
    }

    /// The tab's top bar is pre-filled before the page has drawn; tapped the moment it is there and enabled
    private func tapAsSoonAsShown(_ button: XCUIElement) {
        XCTAssertTrue(button.waitForExistence(timeout: 60))
        let start = Date()
        while !button.isHittable, Date().timeIntervalSince(start) < 10 {
            usleep(50_000)
        }
        button.tap()
    }
}
