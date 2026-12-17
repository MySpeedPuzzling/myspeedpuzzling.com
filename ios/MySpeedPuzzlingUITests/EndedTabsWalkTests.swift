import XCTest

/// Tabs whose web content process iOS ended while they were hidden show their page when opened (WebProcessWatch.swift
/// EndedPage; blank tabs reported 2026-12-15). Needs the site and `ios/ci/end_web_processes.sh`, which ends the
/// simulator's web processes when the test asks:
///
///     ios/ci/end_web_processes.sh <simulator udid> <dir> &
///     TEST_RUNNER_MSP_END_PROCESSES=<dir> xcodebuild … -only-testing:MySpeedPuzzlingUITests/EndedTabsWalkTests test
final class EndedTabsWalkTests: XCTestCase {
    private let app = XCUIApplication()
    private var dir = ""

    override func setUpWithError() throws {
        dir = ProcessInfo.processInfo.environment["MSP_END_PROCESSES"] ?? ""
        try XCTSkipIf(dir.isEmpty, "Needs the site and ios/ci/end_web_processes.sh (MSP_END_PROCESSES)")
        continueAfterFailure = true
        app.launch()
        XCTAssertTrue(pageText.waitForExistence(timeout: 90))
        // The tabs load hidden 1.0 / 1.6 / 2.2 s after the first page
        sleep(10)
    }

    func testTabsNeverOpenedEndedInTheBackground() throws {
        XCUIDevice.shared.press(.home)
        sleep(3)
        try endWebProcesses()
        app.activate()
        assertEveryTabShowsItsPage()
    }

    func testTabsNeverOpenedEndedWhileTheAppIsInFront() throws {
        try endWebProcesses()
        assertEveryTabShowsItsPage()
    }

    /// Hotwire's own part: tabs opened before
    func testTabsOpenedBefore() throws {
        for name in ["Puzzles", "Community", "Me", "Home"] {
            app.tabBars.buttons[name].tap()
            sleep(3)
        }
        XCUIDevice.shared.press(.home)
        sleep(3)
        try endWebProcesses()
        app.activate()
        assertEveryTabShowsItsPage()
    }

    /// Opened before and hidden: they wait until they are opened again (EndedPage.Recovery.whenShown)
    func testTabsOpenedBeforeEndedWhileTheAppIsInFront() throws {
        for name in ["Puzzles", "Community", "Me", "Home"] {
            app.tabBars.buttons[name].tap()
            sleep(3)
        }
        try endWebProcesses()
        assertEveryTabShowsItsPage()
    }

    /// A closed sheet's web view ends too: the menu opens with its links
    func testTheMenuOpenedAgain() throws {
        openAndCloseTheMenu()
        XCUIDevice.shared.press(.home)
        sleep(3)
        try endWebProcesses()
        app.activate()
        sleep(3)
        openAndCloseTheMenu()
        assertEveryTabShowsItsPage()
    }

    /// The page in front ends again right after it came back: our error screen instead of load after load (EndedPageLoop),
    /// its Try again brings the page, and the other tabs - not loaded again meanwhile - show theirs when opened
    func testThePageInFrontEndingTwiceInARow() throws {
        try endWebProcesses()
        XCTAssertTrue(pageText.waitForExistence(timeout: 15), "the first time it loads again by itself")
        sleep(2)
        // Only the page in front is back: the hidden tabs wait until they are opened
        try endWebProcesses(atLeast: 1)
        let tryAgain = app.buttons["Try again"].firstMatch
        XCTAssertTrue(tryAgain.waitForExistence(timeout: 10), "the second time the error screen")
        XCTAssertTrue(app.staticTexts["This page keeps stopping"].exists)
        sleep(3)
        XCTAssertTrue(tryAgain.exists, "never again by itself")
        tryAgain.tap()
        XCTAssertTrue(tryAgain.waitForNonExistence(timeout: 15))
        XCTAssertTrue(pageText.waitForExistence(timeout: 15), "Try again brings the page")
        assertEveryTabShowsItsPage()
    }

    private var pageText: XCUIElement { app.webViews.staticTexts.firstMatch }

    private func assertEveryTabShowsItsPage() {
        sleep(3)
        for name in ["Me", "Community", "Puzzles", "Home", "Me"] {
            app.tabBars.buttons[name].tap()
            XCTAssertTrue(pageText.waitForExistence(timeout: 15), "\(name) shows its page")
        }
    }

    private func openAndCloseTheMenu() {
        app.navigationBars.buttons["More"].firstMatch.tap()
        let sheet = app.webViews.staticTexts["Explore"].firstMatch
        XCTAssertTrue(sheet.waitForExistence(timeout: 15), "the menu shows its page")
        // A tap above the sheet closes it
        for _ in 0..<3 where sheet.exists {
            app.windows.firstMatch.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.08)).tap()
            _ = sheet.waitForNonExistence(timeout: 3)
        }
    }

    private func endWebProcesses(atLeast expected: Int = 4) throws {
        let done = dir + "/done"
        try? FileManager.default.removeItem(atPath: done)
        try "x".write(toFile: dir + "/ask", atomically: true, encoding: .utf8)
        for _ in 0..<40 where !FileManager.default.fileExists(atPath: done) {
            usleep(500_000)
        }
        let ended = try Int(String(contentsOfFile: done, encoding: .utf8).trimmingCharacters(in: .whitespacesAndNewlines))
        // Without this the walk passes while nothing was ended
        XCTAssertGreaterThanOrEqual(ended ?? 0, expected, "the web processes of the tabs were ended")
        sleep(2)
    }
}
