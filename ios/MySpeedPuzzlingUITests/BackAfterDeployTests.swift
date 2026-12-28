import XCTest

/// Back shows a page that answers, whatever happened to the site meanwhile (native-chrome.md "Back after a deploy", the
/// frozen Me tab of 2026-12-13). Hotwire iOS 1.3.1 loaded the page just left again instead of the one Back reveals, which
/// stayed a picture. Walked through `ios/ci/deploy_probe_proxy.py` with a signed-in simulator (or MSP_WALK_EMAIL /
/// MSP_WALK_PASSWORD): `TEST_RUNNER_MSP_PROBE=http://localhost:8123 xcodebuild …
/// -only-testing:MySpeedPuzzlingUITests/BackAfterDeployTests test`
final class BackAfterDeployTests: XCTestCase {
    private var app: XCUIApplication!
    private var probe = ""

    override func setUpWithError() throws {
        probe = ProcessInfo.processInfo.environment["MSP_PROBE"] ?? ""
        try XCTSkipIf(probe.isEmpty, "Needs the site behind the probe proxy (MSP_PROBE)")
        continueAfterFailure = false
        tell("up")
        app = XCUIApplication()
        app.launch()
        signInIfNeeded(app)
        app.tabBars.buttons["Me"].tap()
        XCTAssertTrue(tile("My data").waitForExistence(timeout: 30))
        sleep(3)
    }

    override func tearDown() {
        if !probe.isEmpty { tell("up") }
    }

    func testBackAfterADeploy() {
        open("My data")
        tell("deploy")
        back()
        assertTheMePageAnswers()
    }

    func testTheTabTappedAgainAfterADeploy() {
        open("My data")
        tell("deploy")
        app.tabBars.buttons["Me"].tap()
        assertTheMePageAnswers()
    }

    func testASwipeBackAfterADeploy() {
        open("My data")
        tell("deploy")
        swipeBack(to: 0.95)
        assertTheMePageAnswers()
    }

    /// Me from another tab goes back to its menu while it is hidden (MeTab): its first visit after a deploy, and nobody has
    /// seen the page yet. Tapped through quickly, as in the report from a phone (Sentry IOS-19, 2026-12-28)
    func testMeFromAnotherTabAfterADeploy() {
        open("My data")
        // The check ends on that page again
        for pause in [0.0, 0.3, 0.8, 0.1, 0.5] {
            tell("deploy")
            for tab in ["Home", "Community"] {
                app.tabBars.buttons[tab].tap()
                usleep(UInt32(pause * 1_000_000))
            }
            app.tabBars.buttons["Me"].tap()
            assertTheMePageAnswers()
        }
    }

    /// The same, and the player leaves the app before the page is there
    func testTheAppLeftWhileMeLoadsAfterADeploy() {
        open("My data")
        for pause in [0.0, 0.3, 0.6, 0.8, 1.5] {
            app.tabBars.buttons["Community"].tap()
            sleep(2)
            tell("deploy")
            app.tabBars.buttons["Me"].tap()
            usleep(UInt32(pause * 1_000_000))
            XCUIDevice.shared.press(.home)
            sleep(2)
            app.activate()
            app.tabBars.buttons["Puzzles"].tap()
            sleep(1)
            app.tabBars.buttons["Me"].tap()
            assertTheMePageAnswers()
        }
    }

    /// The finger goes back: the page that stays answers, and so does the one under it later
    func testACancelledSwipeBackAfterADeploy() {
        open("My data")
        tell("deploy")
        swipeBack(to: 0.25, thenBack: true)
        sleep(3)
        assertAnswers()
        back()
        assertTheMePageAnswers()
    }

    /// Community is kept for Back (class B): its copy comes at once, the refresh then finds the new files
    func testBackToAKeptPageAfterADeploy() {
        for _ in 0..<3 {
            app.tabBars.buttons["Community"].tap()
            let events = app.webViews.links.matching(NSPredicate(format: "label CONTAINS 'upcoming event'")).firstMatch
            XCTAssertTrue(events.waitForExistence(timeout: 30))
            events.tap()
            XCTAssertTrue(backButton.waitForExistence(timeout: 10), "the events opened")
            sleep(3)
            tell("deploy")
            back()
            sleep(4)
            assertAnswers()
            XCTAssertTrue(events.waitForExistence(timeout: 10), "Community is there")
        }
    }

    func testBackWhileTheSiteIsDown() {
        open("My data")
        tell("down")
        back()
        sleep(6)
        tell("up")
        let retry = app.buttons["Try again"].firstMatch
        if retry.waitForExistence(timeout: 20) { retry.tap() }
        assertTheMePageAnswers()
    }

    /// A pushed page with files of its own (online competitions, live results; the proxy makes Import one): no deploy needed
    func testBackFromAPageWithItsOwnFiles() {
        open("Import")
        back()
        assertTheMePageAnswers()
    }

    // MARK: - Steps

    private func tile(_ name: String) -> XCUIElement {
        app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH %@", name)).firstMatch
    }

    private func open(_ name: String) {
        tile(name).tap()
        XCTAssertTrue(backButton.waitForExistence(timeout: 10), "\(name) opened")
        sleep(3)
    }

    private var backButton: XCUIElement {
        app.navigationBars.buttons.matching(NSPredicate(format: "identifier == 'BackButton' OR label == 'Back'")).firstMatch
    }

    private func back() {
        if backButton.waitForExistence(timeout: 3), backButton.isHittable {
            backButton.tap()
        } else {
            swipeBack(to: 0.95)
        }
    }

    private func swipeBack(to x: CGFloat, thenBack: Bool = false) {
        let window = app.windows.firstMatch
        let start = window.coordinate(withNormalizedOffset: CGVector(dx: 0.0, dy: 0.5))
        let end = window.coordinate(withNormalizedOffset: CGVector(dx: x, dy: 0.5))
        start.press(forDuration: 0.05, thenDragTo: end, withVelocity: thenBack ? .slow : .fast, thenHoldForDuration: thenBack ? 1 : 0)
    }

    /// Its own tile opens a page: the picture of 2026-12-13 did not
    private func assertTheMePageAnswers(line: UInt = #line) {
        sleep(4)
        let shot = XCTAttachment(screenshot: app.screenshot())
        shot.lifetime = .keepAlways
        add(shot)
        XCTAssertTrue(tile("My data").waitForExistence(timeout: 10), "the Me page is there", line: line)
        assertAnswers(line: line)
        tile("My data").tap()
        XCTAssertTrue(backButton.waitForExistence(timeout: 10), "its links work", line: line)
    }

    /// ☰ goes through the page in front
    private func assertAnswers(line: UInt = #line) {
        app.navigationBars.buttons["More"].firstMatch.tap()
        let sheet = app.webViews.staticTexts["Explore"].firstMatch
        XCTAssertTrue(sheet.waitForExistence(timeout: 10), "the top bar answers", line: line)
        for _ in 0..<3 where sheet.exists {
            app.windows.firstMatch.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.08)).tap()
            _ = sheet.waitForNonExistence(timeout: 3)
        }
    }

    private func tell(_ action: String) {
        guard let url = URL(string: "\(probe)/__probe/\(action)") else { return }
        let done = expectation(description: action)
        URLSession.shared.dataTask(with: url) { _, _, _ in done.fulfill() }.resume()
        wait(for: [done], timeout: 10)
    }
}

extension XCTestCase {
    /// With MSP_WALK_EMAIL / MSP_WALK_PASSWORD, for the walks that need an account (MeTabWalkTests too)
    func signInIfNeeded(_ app: XCUIApplication) {
        let environment = ProcessInfo.processInfo.environment
        let signIn = app.navigationBars.buttons["Sign in"].firstMatch
        guard signIn.waitForExistence(timeout: 12) else { return }
        signIn.tap()
        let email = app.webViews.textFields.firstMatch
        XCTAssertTrue(email.waitForExistence(timeout: 30))
        email.tap()
        // The form fills in who signed in here last: written over, never added to
        let player = environment["MSP_WALK_EMAIL"] ?? ""
        if let filled = email.value as? String, !filled.isEmpty, filled != player {
            email.press(forDuration: 1.2)
            let all = app.menuItems["Select All"]
            if all.waitForExistence(timeout: 3) {
                all.tap()
            }
        }
        if (email.value as? String) != player {
            email.typeText(player)
        }
        let password = app.webViews.secureTextFields.firstMatch
        password.tap()
        password.typeText((environment["MSP_WALK_PASSWORD"] ?? "") + "\n")
        XCTAssertTrue(signIn.waitForNonExistence(timeout: 30), "signed in")
        sleep(6)
    }
}
