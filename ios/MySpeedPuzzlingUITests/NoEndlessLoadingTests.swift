import XCTest

/// A server that takes every request and answers none ends in the error screen, never in endless loading (LoadLimit.swift,
/// the website's native_visit_limit.js; native-chrome.md "No endless loading"). Walked as a guest through
/// `ios/ci/deploy_probe_proxy.py`: `TEST_RUNNER_MSP_PROBE=http://localhost:8123 xcodebuild …
/// -only-testing:MySpeedPuzzlingUITests/NoEndlessLoadingTests test`. Each walk prints how long the error screen took.
final class NoEndlessLoadingTests: XCTestCase {
    private var app: XCUIApplication!
    private var probe = ""

    override func setUpWithError() throws {
        probe = ProcessInfo.processInfo.environment["MSP_PROBE"] ?? ""
        try XCTSkipIf(probe.isEmpty, "Needs the site behind the probe proxy (MSP_PROBE)")
        continueAfterFailure = false
        tell("up")
        app = XCUIApplication()
    }

    override func tearDown() {
        if !probe.isEmpty { tell("up") }
    }

    func testTheAppStarts() {
        tell("hang")
        app.launch()
        assertTheErrorScreen(within: 30)
        tell("up")
        XCTAssertTrue(retry.waitForNonExistence(timeout: 45), "the page loads by itself")
        assertAPage()
    }

    func testAPageOpenedFromALink() {
        openTheEventsWhileNothingAnswers()
        assertTheErrorScreen(within: 45)
        // The server answers again: the page loads by itself, at the next quiet check at the latest
        tell("up")
        XCTAssertTrue(retry.waitForNonExistence(timeout: 45), "the page loads by itself")
        assertAPage()
        back()
        XCTAssertTrue(events.waitForExistence(timeout: 20), "Back shows Community")
    }

    /// The same page at another address: Turbo calls it a refresh, the app opens it as a new screen
    func testAFilterOnThePage() {
        app.launch()
        assertAPage()
        app.tabBars.buttons["Community"].tap()
        let list = app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH 'Browse all puzzlers'")).firstMatch
        XCTAssertTrue(list.waitForExistence(timeout: 40))
        sleep(6)
        list.tap()
        let solo = app.webViews.links["Solo"].firstMatch
        XCTAssertTrue(solo.waitForExistence(timeout: 40))
        sleep(2)
        tell("hang")
        solo.tap()
        sleep(6)
        keepScreenshot("filter")
        XCTAssertFalse(solo.exists, "a new screen, the old page is gone")
        XCTAssertTrue(app.staticTexts["This is taking longer than usual"].waitForExistence(timeout: 8), "the loading logo, then the hint")
        assertTheErrorScreen(within: 45)
        tell("up")
        XCTAssertTrue(retry.waitForNonExistence(timeout: 45), "the page loads by itself")
        XCTAssertTrue(solo.waitForExistence(timeout: 20))
    }

    /// A loaded page with nothing in it (EmptyPage.swift) is loaded again by itself
    func testAnEmptyPageComesBack() {
        openTheEvents(while: "empty")
        sleep(4)
        XCTAssertEqual(tell("empties"), "1")
        keepScreenshot("empty")
        tell("up")
        assertAPage()
    }

    /// The first page of a start: it counts as loaded before its pictures are there
    func testAnEmptyFirstPageComesBack() {
        tell("empty")
        app.launch()
        for _ in 0..<40 where tell("empties") == "0" { usleep(250_000) }
        XCTAssertNotEqual(tell("empties"), "0", "the first page came empty")
        sleep(1)
        tell("up")
        assertAPage()
    }

    /// The server keeps sending an empty page: loaded again once, never in a loop, not after another app either
    func testAPageThatStaysEmptyIsLoadedAgainOnce() {
        openTheEvents(while: "empty")
        sleep(25)
        XCTAssertEqual(tell("empties"), "2")
        XCUIDevice.shared.press(.home)
        sleep(2)
        app.activate()
        sleep(12)
        XCTAssertEqual(tell("empties"), "2")
        tell("up")
        back()
        XCTAssertTrue(events.waitForExistence(timeout: 20))
        events.tap()
        XCTAssertTrue(backButton.waitForExistence(timeout: 10))
        assertAPage()
    }

    /// ☰ tapped before the page is there, and the page comes with other buttons than the ones it was tapped among
    func testATapBeforeAPageWithOtherButtons() {
        assertATapIsKept(whenThePageComes: "otherbar")
    }

    func testATapBeforeThePage() {
        assertATapIsKept(whenThePageComes: "up")
    }

    private func assertATapIsKept(whenThePageComes answer: String) {
        openTheEventsWhileNothingAnswers()
        sleep(2)
        app.navigationBars.buttons["More"].firstMatch.tap()
        sleep(1)
        tell(answer)
        XCTAssertTrue(app.webViews.staticTexts["Explore"].firstMatch.waitForExistence(timeout: 20), "the menu opens with the page")
    }

    func testBackFromTheErrorScreen() {
        openTheEventsWhileNothingAnswers()
        assertTheErrorScreen(within: 45)
        tell("up")
        back()
        XCTAssertTrue(events.waitForExistence(timeout: 20), "Back shows Community")
        XCTAssertFalse(retry.exists)
        events.tap()
        XCTAssertTrue(backButton.waitForExistence(timeout: 10))
        assertAPage()
    }

    func testBackWhileThePageLoads() {
        openTheEventsWhileNothingAnswers()
        sleep(4)
        tell("up")
        back()
        XCTAssertTrue(events.waitForExistence(timeout: 20), "Back shows Community")
        sleep(20)
        XCTAssertFalse(retry.exists, "the page left never fails over the one shown")
        XCTAssertTrue(events.exists)
    }

    /// A form waits as long as it takes: one request, no error screen, its late answer is shown
    func testAFormIsSentOnceAndWaits() {
        app.launch()
        let signIn = app.navigationBars.buttons["Sign in"].firstMatch
        XCTAssertTrue(signIn.waitForExistence(timeout: 40))
        signIn.tap()
        let email = app.webViews.textFields.firstMatch
        XCTAssertTrue(email.waitForExistence(timeout: 30))
        email.tap()
        email.typeText("nobody@example.com")
        let password = app.webViews.secureTextFields.firstMatch
        password.tap()
        password.typeText("not-the-password")
        tell("hang")
        password.typeText("\n")
        sleep(35)
        XCTAssertFalse(retry.exists, "no error screen over a form on its way")
        XCTAssertEqual(tell("posts"), "1")
        tell("up")
        sleep(8)
        XCTAssertEqual(tell("posts"), "1", "never sent again")
        XCTAssertTrue(app.webViews.textFields.firstMatch.exists, "the form's answer")
    }

    // MARK: - The reason (LoadReason.swift)

    /// Our server takes requests and never answers, the rest of the internet works. Back up, the page comes by itself
    func testTheReasonIsOurServer() {
        tell("hang")
        app.launch()
        XCTAssertTrue(app.staticTexts["This is taking longer than usual"].waitForExistence(timeout: 14), "said under the logo")
        keepScreenshot("slow")
        assertTheReason("server")
        tell("up")
        XCTAssertTrue(retry.waitForNonExistence(timeout: 45), "the page loads by itself")
        assertAPage()
    }

    func testTheReasonIsTheConnection() {
        app.launchArguments = ["-MSPProbeNoInternet", "YES"]
        tell("hang")
        app.launch()
        assertTheReason("connection")
        tell("up")
        retry.tap()
        assertAPage()
    }

    func testTheReasonIsThePhoneOffline() {
        app.launchArguments = ["-MSPProbeNoInternet", "YES", "-MSPProbeOffline", "YES"]
        tell("down")
        app.launch()
        assertTheReason("offline")
        XCTAssertTrue(retry.exists, "a way out should iOS be wrong")
        tell("up")
        XCTAssertTrue(retry.waitForNonExistence(timeout: 20), "the page loads by itself")
        assertAPage()
    }

    /// Our server answers the tiny request, the page never comes: loaded again by itself once, then said
    func testTheReasonIsThePage() {
        tell("stuck")
        app.launch()
        assertTheReason("page", within: 70)
        XCTAssertTrue(app.buttons["Contact support"].firstMatch.exists)
        sleep(20)
        XCTAssertTrue(reason("page").exists, "no endless loop")
        tell("up")
        retry.tap()
        assertAPage()
    }

    /// The same for a page opened from a link: the website gives it up after 12 s (native_visit_limit.js). Said at once,
    /// nothing asks for the page again, and it stays the player's decision when the server is quick again
    func testAPageFromALinkOurServerIsSlowWith() {
        openTheEvents(while: "stuck")
        assertTheReason("page", within: 20)
        XCTAssertTrue(app.buttons["Contact support"].firstMatch.exists)
        // Still slow: one load of 16 s, not repeated by itself
        retry.tap()
        XCTAssertTrue(reason("page").waitForNonExistence(timeout: 5), "the loading logo")
        assertTheReason("page", within: 24)
        tell("up")
        sleep(20)
        XCTAssertTrue(reason("page").exists, "not loaded by itself")
        retry.tap()
        assertAPage()
        back()
        XCTAssertTrue(events.waitForExistence(timeout: 20), "Back shows Community")
    }

    func testTheReasonIsTroubleOnOurServer() {
        tell("trouble")
        app.launch()
        assertTheReason("trouble")
        tell("up")
        XCTAssertTrue(retry.waitForNonExistence(timeout: 45), "the page loads by itself")
        assertAPage()
    }

    /// Only Apple's address answers: a network may keep us out, the app does not guess
    func testTheReasonIsUnclear() {
        app.launchArguments = ["-MSPProbeNoCloudflare", "YES"]
        tell("hang")
        app.launch()
        assertTheReason("unclear")
        tell("up")
        XCTAssertTrue(retry.waitForNonExistence(timeout: 45), "the page loads by itself")
        assertAPage()
    }

    /// The largest text: everything can still be read and reached
    func testTheReasonAtTheLargestText() {
        app.launchArguments = ["-UIPreferredContentSizeCategoryName", "UICTContentSizeCategoryAccessibilityXXXL"]
        tell("hang")
        app.launch()
        assertTheReason("server")
        for _ in 0..<6 where !retry.isHittable { app.swipeUp() }
        XCTAssertTrue(retry.isHittable, "Try again is reached by scrolling")
        keepScreenshot("reason-large")
        tell("up")
        retry.tap()
        assertAPage()
    }

    /// The other error screens scroll too: here too many requests, the longest one
    func testTheOtherErrorScreensAtTheLargestText() {
        app.launchArguments = ["-UIPreferredContentSizeCategoryName", "UICTContentSizeCategoryAccessibilityXXXL"]
        app.launch()
        assertAPage()
        openTheEvents(while: "limited", launch: false)
        let support = app.buttons["Contact support"].firstMatch
        XCTAssertTrue(support.waitForExistence(timeout: 20))
        keepScreenshot("limited-large")
        XCTAssertFalse(support.isHittable, "longer than the screen, or this walk shows nothing")
        for _ in 0..<6 where !support.isHittable { app.swipeUp() }
        XCTAssertTrue(support.isHittable, "reached by scrolling")
        keepScreenshot("limited-large-scrolled")
    }

    // MARK: - Steps

    private func reason(_ name: String) -> XCUIElement {
        app.staticTexts.matching(identifier: "error-reason-\(name)").firstMatch
    }

    private func assertTheReason(_ name: String, within seconds: TimeInterval = 45, line: UInt = #line) {
        XCTAssertTrue(reason(name).waitForExistence(timeout: seconds), "the reason: \(name)", line: line)
        keepScreenshot("reason-\(name)")
    }

    private func keepScreenshot(_ name: String) {
        let shot = XCTAttachment(screenshot: app.screenshot())
        shot.name = name
        shot.lifetime = .keepAlways
        add(shot)
    }

    private var retry: XCUIElement { app.buttons["Try again"].firstMatch }

    private var events: XCUIElement {
        app.webViews.links.matching(NSPredicate(format: "label CONTAINS 'upcoming event'")).firstMatch
    }

    private var backButton: XCUIElement {
        app.navigationBars.buttons.matching(NSPredicate(format: "identifier == 'BackButton' OR label == 'Back'")).firstMatch
    }

    private func back() {
        XCTAssertTrue(backButton.waitForExistence(timeout: 5))
        backButton.tap()
    }

    private func openTheEventsWhileNothingAnswers() {
        openTheEvents(while: "hang")
    }

    private func openTheEvents(while state: String, launch: Bool = true) {
        if launch { app.launch() }
        assertAPage()
        app.tabBars.buttons["Community"].tap()
        XCTAssertTrue(events.waitForExistence(timeout: 40))
        // The other tabs load in the background first
        sleep(6)
        // At the largest text it is below the screen
        for _ in 0..<4 where !events.isHittable { app.swipeUp() }
        tell(state)
        events.tap()
    }

    private func assertTheErrorScreen(within seconds: TimeInterval, line: UInt = #line) {
        let start = Date()
        XCTAssertTrue(retry.waitForExistence(timeout: seconds), "no endless loading", line: line)
        print("error screen after \(Int(Date().timeIntervalSince(start))) s")
        let shot = XCTAttachment(screenshot: app.screenshot())
        shot.lifetime = .keepAlways
        add(shot)
    }

    private func assertAPage(line: UInt = #line) {
        XCTAssertTrue(app.webViews.staticTexts.firstMatch.waitForExistence(timeout: 40), "a page is shown", line: line)
    }

    @discardableResult
    private func tell(_ action: String) -> String {
        guard let url = URL(string: "\(probe)/__probe/\(action)") else { return "" }
        let done = expectation(description: action)
        var answer = ""
        URLSession.shared.dataTask(with: url) { data, _, _ in
            answer = data.flatMap { String(data: $0, encoding: .utf8) } ?? ""
            done.fulfill()
        }.resume()
        wait(for: [done], timeout: 10)
        return answer
    }
}
