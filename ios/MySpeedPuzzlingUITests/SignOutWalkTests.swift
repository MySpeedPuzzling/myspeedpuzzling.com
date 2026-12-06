import XCTest

/// Sign in from the top bar's sheet, then log out from the Me tab's You page: the app lands at Home's
/// welcome page (native-chrome.md "Auth state: the reporting tab"; that Home loads it once was read from the shell's
/// routes, not asserted here). A walk against a local site with a password account of its own:
/// `TEST_RUNNER_MSP_SITE_TESTS=1 TEST_RUNNER_MSP_WALK_EMAIL=… TEST_RUNNER_MSP_WALK_PASSWORD=… xcodebuild …
/// -only-testing:MySpeedPuzzlingUITests/SignOutWalkTests test`
final class SignOutWalkTests: XCTestCase {
    private var app: XCUIApplication!

    override func setUpWithError() throws {
        let environment = ProcessInfo.processInfo.environment
        try XCTSkipUnless(environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        try XCTSkipUnless(environment["MSP_WALK_EMAIL"] != nil && environment["MSP_WALK_PASSWORD"] != nil, "Needs an account")
        continueAfterFailure = false
        app = XCUIApplication()
        app.launch()
    }

    func testLogOutFromAnotherTabLandsAtHome() throws {
        let environment = ProcessInfo.processInfo.environment
        let signIn = app.navigationBars.buttons["Sign in"].firstMatch
        if signIn.waitForExistence(timeout: 60) {
            signIn.tap()
            let email = app.webViews.textFields.firstMatch
            XCTAssertTrue(email.waitForExistence(timeout: 30))
            email.tap()
            email.typeText(environment["MSP_WALK_EMAIL"] ?? "")
            let password = app.webViews.secureTextFields.firstMatch
            password.tap()
            password.typeText((environment["MSP_WALK_PASSWORD"] ?? "") + "\n")
            XCTAssertTrue(signIn.waitForNonExistence(timeout: 30), "signed in")
        }
        // The tabs start over signed in
        sleep(4)

        // Log out from the Me tab's You page (the ☰ sheet is about the site only)
        app.tabBars.buttons["Me"].tap()
        let logOut = app.webViews.links.containing(NSPredicate(format: "label CONTAINS[c] %@", "Log out")).firstMatch
        XCTAssertTrue(logOut.waitForExistence(timeout: 60))
        sleep(2)
        for _ in 0..<6 where !logOut.isHittable {
            app.webViews.firstMatch.swipeUp()
        }
        logOut.tap()

        XCTAssertTrue(app.navigationBars.buttons["Sign in"].firstMatch.waitForExistence(timeout: 30), "signed out")
        XCTAssertTrue(app.tabBars.buttons["Home"].isSelected, "landed at Home")
        sleep(5)
    }
}
