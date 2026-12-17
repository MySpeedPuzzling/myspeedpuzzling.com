import XCTest

/// A tap on Me from another tab always shows the Me menu (MeTab.swift, native-chrome.md "Me always opens the menu").
/// Walked through `ios/ci/deploy_probe_proxy.py` like BackAfterDeployTests, with the same environment; the cases with ended
/// pages need `ios/ci/end_web_processes.sh` too (MSP_END_PROCESSES, EndedTabsWalkTests).
final class MeTabWalkTests: XCTestCase {
    private let app = XCUIApplication()
    private var probe = ""

    override func setUpWithError() throws {
        probe = ProcessInfo.processInfo.environment["MSP_PROBE"] ?? ""
        try XCTSkipIf(probe.isEmpty, "Needs the site behind the probe proxy (MSP_PROBE)")
        continueAfterFailure = false
        tell("up")
        app.launch()
        signInIfNeeded(app)
        tab("Me")
        XCTAssertTrue(tile("My data").waitForExistence(timeout: 30))
        sleep(3)
    }

    override func tearDown() {
        if !probe.isEmpty { tell("up") }
    }

    func testFromAnotherTabToTheMenu() {
        for other in ["Puzzles", "Community", "Home"] {
            open("My data")
            tab(other)
            sleep(2)
            tab("Me")
            // At once: the menu's picture is there before its page is
            XCTAssertFalse(backButton.waitForExistence(timeout: 1), "no page over the menu after \(other)")
            assertTheMenuAnswers()
            back()
            XCTAssertTrue(tile("My data").waitForExistence(timeout: 10), "Back from the tile")
            sleep(2)
        }
    }

    func testQuicklyThereAndBack() {
        open("My data")
        tab("Puzzles")
        tab("Me")
        assertTheMenuAnswers()
    }

    /// Also what a Hotwire update can break (its PR #278): a pop after the menu itself was shown by a tab tap. LostPage would
    /// load the frozen menu again after 1.5 s, so look at the recording then
    func testFromTheMenuItself() {
        for _ in 0..<2 {
            tab("Puzzles")
            sleep(1)
            tab("Me")
            assertTheMenuAnswers()
        }
    }

    func testTheOtherTabsKeepTheirPlace() {
        tab("Community")
        let events = app.webViews.links.matching(NSPredicate(format: "label CONTAINS 'upcoming event'")).firstMatch
        XCTAssertTrue(events.waitForExistence(timeout: 30))
        events.tap()
        XCTAssertTrue(backButton.waitForExistence(timeout: 10), "the events opened")
        sleep(2)
        tab("Me")
        sleep(2)
        tab("Community")
        XCTAssertTrue(backButton.waitForExistence(timeout: 5), "still on the events")
    }

    func testTypedTextStaysAndASecondTapLeavesIt() {
        openEditProfile()
        let field = app.webViews.textFields.firstMatch
        field.tap()
        field.typeText("Walk")
        let typed = field.value as? String
        app.webViews.staticTexts.firstMatch.tap()
        sleep(1)
        tab("Puzzles")
        sleep(2)
        tab("Me")
        XCTAssertTrue(backButton.waitForExistence(timeout: 5), "still on the form")
        XCTAssertEqual(app.webViews.textFields.firstMatch.value as? String, typed)
        tab("Me")
        assertTheMenuAnswers()
    }

    func testAnUntouchedFormGoes() {
        openEditProfile()
        // Read, not changed: the page's own guesses (time zone, country) do not count
        app.webViews.firstMatch.swipeUp()
        app.webViews.firstMatch.swipeUp()
        tab("Puzzles")
        sleep(2)
        tab("Me")
        assertTheMenuAnswers()
    }

    func testAfterADeploy() {
        open("My data")
        tab("Puzzles")
        sleep(2)
        tell("deploy")
        tab("Me")
        assertTheMenuAnswers()
    }

    func testWhileTheSiteIsDown() {
        open("My data")
        tab("Puzzles")
        sleep(2)
        tell("down")
        tab("Me")
        sleep(6)
        tell("up")
        let retry = app.buttons["Try again"].firstMatch
        if retry.waitForExistence(timeout: 20), retry.isHittable { retry.tap() }
        assertTheMenuAnswers()
    }

    /// The page over the menu never answered: the tab is left while it loads
    func testLeftWhileThePageLoads() {
        tell("hang")
        tile("My data").tap()
        sleep(2)
        tab("Puzzles")
        sleep(1)
        tab("Me")
        sleep(2)
        tell("up")
        assertTheMenuAnswers()
    }

    func testEndedWhileHidden() throws {
        open("My data")
        tab("Puzzles")
        sleep(2)
        try endWebProcesses()
        tab("Me")
        assertTheMenuAnswers()
    }

    func testEndedInTheBackgroundBehindAnotherTab() throws {
        open("My data")
        tab("Puzzles")
        XCUIDevice.shared.press(.home)
        sleep(3)
        try endWebProcesses()
        app.activate()
        tab("Me")
        assertTheMenuAnswers()
    }

    /// Hotwire loads the page in front again itself as the app returns; the tab is left and tapped meanwhile
    func testEndedInTheBackgroundInFront() throws {
        open("My data")
        XCUIDevice.shared.press(.home)
        sleep(3)
        try endWebProcesses()
        app.activate()
        tab("Puzzles")
        tab("Me")
        assertTheMenuAnswers()
    }

    /// The My puzzling widget opens the statistics in Me: the page it asks for, not the menu
    func testALinkIntoMeOpensItsPage() throws {
        open("My data")
        tab("Puzzles")
        sleep(2)
        app.open(try XCTUnwrap(URL(string: "com.myspeedpuzzling.app:/widget/stats/month")))
        sleep(8)
        let shot = XCTAttachment(screenshot: app.screenshot())
        shot.lifetime = .keepAlways
        add(shot)
        XCTAssertTrue(app.tabBars.buttons["Me"].isSelected)
        XCTAssertTrue(backButton.exists, "a page opened over the menu")
        // The page it asks for, not the one left there
        XCTAssertTrue(app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH 'Statistics'")).firstMatch.exists, "the statistics")
        XCTAssertFalse(tile("My data").exists)
        tab("Puzzles")
        sleep(2)
        tab("Me")
        assertTheMenuAnswers()
    }

    // MARK: - Steps

    private func tab(_ name: String) {
        app.tabBars.buttons[name].tap()
    }

    private func tile(_ name: String) -> XCUIElement {
        app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH %@", name)).firstMatch
    }

    private func open(_ name: String) {
        XCTAssertTrue(tile(name).waitForExistence(timeout: 15))
        tile(name).tap()
        XCTAssertTrue(backButton.waitForExistence(timeout: 10), "\(name) opened")
        sleep(3)
    }

    private func openEditProfile() {
        open("Settings")
        let profile = app.webViews.links.matching(NSPredicate(format: "label CONTAINS 'Edit profile'")).firstMatch
        XCTAssertTrue(profile.waitForExistence(timeout: 15))
        profile.tap()
        XCTAssertTrue(app.webViews.textFields.firstMatch.waitForExistence(timeout: 15), "the form is there")
    }

    private var backButton: XCUIElement {
        app.navigationBars.buttons.matching(NSPredicate(format: "identifier == 'BackButton' OR label == 'Back'")).firstMatch
    }

    private func back() {
        backButton.tap()
    }

    /// No page over it, its own tile opens a page
    private func assertTheMenuAnswers(line: UInt = #line) {
        XCTAssertTrue(tile("My data").waitForExistence(timeout: 20), "the menu is there", line: line)
        XCTAssertFalse(backButton.exists, "nothing over the menu", line: line)
        sleep(2)
        let shot = XCTAttachment(screenshot: app.screenshot())
        shot.lifetime = .keepAlways
        add(shot)
        tile("My data").tap()
        XCTAssertTrue(backButton.waitForExistence(timeout: 10), "its links work", line: line)
        sleep(1)
    }

    private func tell(_ action: String) {
        guard let url = URL(string: "\(probe)/__probe/\(action)") else { return }
        let done = expectation(description: action)
        URLSession.shared.dataTask(with: url) { _, _, _ in done.fulfill() }.resume()
        wait(for: [done], timeout: 10)
    }

    private func endWebProcesses() throws {
        let dir = ProcessInfo.processInfo.environment["MSP_END_PROCESSES"] ?? ""
        try XCTSkipIf(dir.isEmpty, "Needs ios/ci/end_web_processes.sh (MSP_END_PROCESSES)")
        let done = dir + "/done"
        try? FileManager.default.removeItem(atPath: done)
        try "x".write(toFile: dir + "/ask", atomically: true, encoding: .utf8)
        for _ in 0..<40 where !FileManager.default.fileExists(atPath: done) {
            usleep(500_000)
        }
        let ended = try Int(String(contentsOfFile: done, encoding: .utf8).trimmingCharacters(in: .whitespacesAndNewlines))
        XCTAssertGreaterThanOrEqual(ended ?? 0, 2, "the web processes of the tabs were ended")
        sleep(2)
    }
}
