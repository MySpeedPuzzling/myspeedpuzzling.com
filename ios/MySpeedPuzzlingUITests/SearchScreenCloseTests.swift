import XCTest

/// The search screen's close control (SearchScreen, Cancel - drawn as ✕ on iOS 26+) closes it with the first tap,
/// whatever the keyboard does (F19: after a tap outside the field put the keyboard away, the first tap only focused the
/// field again). Needs the site, so CI (no server) skips it; locally against a running site:
/// `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/SearchScreenCloseTests test`
final class SearchScreenCloseTests: XCTestCase {
    private var app: XCUIApplication!

    /// A text that finds nothing: the page below shows no links a tap outside could hit
    private let textWithoutResults = "qxzqvj"

    override func setUpWithError() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        continueAfterFailure = false
        app = XCUIApplication()
        app.launch()
    }

    func testCloseWithKeyboardUp() throws {
        try openSearch()
        XCTAssertTrue(app.keyboards.firstMatch.exists)
        tapClose()
        assertClosed()
    }

    func testCloseAfterTapOutsideHidKeyboard() throws {
        try openSearch()
        tapOutside()
        tapClose()
        assertClosed()
    }

    func testCloseWithTextAfterTapOutside() throws {
        try openSearch()
        app.searchFields.firstMatch.typeText(textWithoutResults)
        tapOutside()
        tapClose()
        assertClosed()
    }

    func testCloseWithTextAndKeyboardUp() throws {
        try openSearch()
        app.searchFields.firstMatch.typeText(textWithoutResults)
        tapClose()
        assertClosed()
    }

    func testCloseAfterKeyboardSearch() throws {
        try openSearch()
        app.searchFields.firstMatch.typeText(textWithoutResults + "\n")
        waitForKeyboardToHide()
        tapClose()
        assertClosed()
    }

    // MARK: - Steps

    private func openSearch() throws {
        // The tab's page first (the top bar's prefill shows Search before it), settled: a search opened during the
        // home page's first loads can be closed by them
        XCTAssertTrue(app.webViews.links.firstMatch.waitForExistence(timeout: 20))
        sleep(3)
        app.navigationBars.buttons["Search"].firstMatch.tap()

        XCTAssertTrue(app.searchFields.firstMatch.waitForExistence(timeout: 10))
        XCTAssertTrue(app.keyboards.firstMatch.waitForExistence(timeout: 5))
        // A fresh simulator's keyboard tip ("Speed up your typing…")
        let tip = app.buttons["Continue"].firstMatch
        if tip.waitForExistence(timeout: 1) {
            tip.tap()
        }
    }

    /// A tap on the page just below the bar - its top padding, never a link (recent searches move the rest) - the field
    /// gives up the keyboard
    private func tapOutside() {
        let belowBar = app.navigationBars.firstMatch.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 1))
            .withOffset(CGVector(dx: 0, dy: 6))
        belowBar.tap()
        // A tap while the page is still swapping its results can be lost - once more, as a person would
        if !app.keyboards.firstMatch.waitForNonExistence(timeout: 2) {
            belowBar.tap()
        }
        waitForKeyboardToHide()
        XCTAssertTrue(app.searchFields.firstMatch.exists, "the tap outside stays on the search screen")
    }

    private func waitForKeyboardToHide() {
        let gone = NSPredicate(format: "exists == false")
        expectation(for: gone, evaluatedWith: app.keyboards.firstMatch)
        waitForExpectations(timeout: 5)
        // The bar has had its turn (it disables its Cancel as the field stops editing)
        usleep(300_000)
    }

    /// One tap on the close control: the search bar's Cancel - "Close" for VoiceOver where it is drawn as ✕ (iOS 26+)
    private func tapClose() {
        let close = app.navigationBars.buttons.matching(NSPredicate(format: "label IN {'Close', 'Cancel'}")).firstMatch
        XCTAssertTrue(close.waitForExistence(timeout: 5))
        XCTAssertTrue(close.isEnabled, "the close control stays enabled without the keyboard")
        close.tap()
    }

    private func assertClosed() {
        let gone = NSPredicate(format: "exists == false")
        expectation(for: gone, evaluatedWith: app.searchFields.firstMatch)
        waitForExpectations(timeout: 3)
        XCTAssertTrue(app.tabBars.firstMatch.exists)
    }
}
