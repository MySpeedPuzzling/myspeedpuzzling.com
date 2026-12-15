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
        retry.tap()
        assertAPage()
    }

    func testAPageOpenedFromALink() {
        openTheEventsWhileNothingAnswers()
        assertTheErrorScreen(within: 60)
        // The answer comes after all: nobody waits for it any more, the error screen stays until Try again
        tell("up")
        sleep(5)
        XCTAssertTrue(retry.exists, "a late answer changes nothing")
        retry.tap()
        XCTAssertTrue(retry.waitForNonExistence(timeout: 15))
        assertAPage()
        back()
        XCTAssertTrue(events.waitForExistence(timeout: 20), "Back shows Community")
    }

    func testBackFromTheErrorScreen() {
        openTheEventsWhileNothingAnswers()
        assertTheErrorScreen(within: 60)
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

    // MARK: - Steps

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
        app.launch()
        assertAPage()
        app.tabBars.buttons["Community"].tap()
        XCTAssertTrue(events.waitForExistence(timeout: 40))
        // The other tabs load in the background first
        sleep(6)
        tell("hang")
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
