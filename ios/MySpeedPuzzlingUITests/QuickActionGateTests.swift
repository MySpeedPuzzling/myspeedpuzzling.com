import XCTest

/// A guest's Stopwatch / Add time quick action shows ONE sign-in gate on the Add tab - the quick action's, with its own
/// words - not a second gate pushed over the tab's own (QuickActionGateRouteDecisionHandler). Opened from the home
/// screen icon's menu, with the app running and from a cold start. Needs the site (signed out), so CI skips it; locally:
/// `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/QuickActionGateTests test`
final class QuickActionGateTests: XCTestCase {
    private var app: XCUIApplication!
    private let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")

    override func setUpWithError() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        continueAfterFailure = false
        app = XCUIApplication()
    }

    func testStopwatchWhileTheAppRunsAfterTheAddTab() {
        app.launch()
        // The Add tab opened first: its own gate is its first screen
        XCTAssertTrue(app.tabBars.buttons["Add"].waitForExistence(timeout: 60))
        app.tabBars.buttons["Add"].tap()
        XCTAssertTrue(app.webViews.links["Sign in"].firstMatch.waitForExistence(timeout: 60))
        sleep(2)

        openQuickAction("Stopwatch")
        assertOneGate()
    }

    func testStopwatchFromAColdStart() {
        // Not running (the warm test, if it ran before, left it in the background)
        app.terminate()

        openQuickAction("Stopwatch")
        assertOneGate()
    }

    private func openQuickAction(_ title: String) {
        XCUIDevice.shared.press(.home)
        // The home screen's icon (the App Library holds another one without a frame)
        XCTAssertTrue(springboard.icons["MySpeedPuzzling"].firstMatch.waitForExistence(timeout: 10))
        var icon: XCUIElement?
        for attempt in 0..<20 where icon == nil {
            icon = springboard.icons.matching(identifier: "MySpeedPuzzling").allElementsBoundByIndex.first { $0.isHittable }
            guard icon == nil else { break }
            // On another home screen page
            if attempt % 4 == 3 { springboard.swipeLeft() }
            usleep(250_000)
        }
        XCTAssertNotNil(icon)
        icon?.press(forDuration: 1.5)
        let action = springboard.buttons[title].firstMatch
        XCTAssertTrue(action.waitForExistence(timeout: 10))
        action.tap()
    }

    /// The Add tab in front, the quick action's gate (its stopwatch words) on screen, and no Back to a second gate
    private func assertOneGate() {
        XCTAssertTrue(app.wait(for: .runningForeground, timeout: 10))
        XCTAssertTrue(app.tabBars.buttons["Add"].waitForExistence(timeout: 30))
        let stopwatchWords = app.webViews.staticTexts.containing(NSPredicate(format: "label CONTAINS[c] 'stopwatch'")).firstMatch
        XCTAssertTrue(stopwatchWords.waitForExistence(timeout: 60), "the quick action's gate")
        sleep(3)
        // UIKit's back button (‹) - its label is the page below's title
        XCTAssertFalse(app.navigationBars.buttons.matching(identifier: "BackButton").firstMatch.exists, "one gate - nothing to go back to")
        XCTAssertTrue(stopwatchWords.exists, "still the quick action's gate")
    }
}
