import XCTest

/// A Bootstrap modal open in a page under the iOS 26 glass top bar (a guest's members-only modal from a puzzle page's
/// locked difficulty): the strip under the bar is dimmed like the rest of the page, never black (`_native-app.scss`
/// `.modal-backdrop`). A walk for screenshots, against a running site (signed out):
/// `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/ModalUnderGlassBarWalkTests test`
final class ModalUnderGlassBarWalkTests: XCTestCase {
    func testMembersModalOnAPuzzlePage() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        let app = XCUIApplication()
        app.launch()
        // A puzzle page (pushed on Puzzles, under the glass bar): its locked difficulty opens the members-only modal
        XCTAssertTrue(app.tabBars.buttons["Puzzles"].waitForExistence(timeout: 60))
        sleep(3)
        app.tabBars.buttons["Puzzles"].tap()
        let puzzle = app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH %@", "Puzzle 1")).firstMatch
        XCTAssertTrue(puzzle.waitForExistence(timeout: 60))
        puzzle.tap()
        let locked = app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label == %@", "Difficulty")).firstMatch
        XCTAssertTrue(locked.waitForExistence(timeout: 60))
        sleep(2)
        locked.tap()
        // The modal and its backdrop are in; the shell takes the screenshot (simctl io … screenshot) now
        sleep(12)
    }
}
