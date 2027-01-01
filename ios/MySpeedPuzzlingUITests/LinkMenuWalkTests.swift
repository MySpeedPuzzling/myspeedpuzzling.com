import XCTest

/// The long-press link menu (LinkMenu.swift, native-chrome.md "Link menu") against a local site with the fixtures:
/// links to pages get Open / Copy Link / Share…, buttons, tabs and a scroll do not, text stays selectable.
/// `TEST_RUNNER_MSP_SITE_TESTS=1 [TEST_RUNNER_MSP_WALK_SCREENSHOTS=<dir>] xcodebuild … -only-testing:MySpeedPuzzlingUITests/LinkMenuWalkTests test`;
/// the sign-out case also needs `TEST_RUNNER_MSP_WALK_EMAIL` / `TEST_RUNNER_MSP_WALK_PASSWORD` (a password account).
final class LinkMenuWalkTests: XCTestCase {
    private var app: XCUIApplication!
    private let environment = ProcessInfo.processInfo.environment

    override func setUpWithError() throws {
        try XCTSkipUnless(environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        continueAfterFailure = false
        app = XCUIApplication()
        app.launch()
        XCTAssertTrue(app.tabBars.firstMatch.waitForExistence(timeout: 30))
    }

    func testLinksToPagesGetTheMenuAndNothingElseDoes() throws {
        app.tabBars.buttons["Puzzles"].tap()
        let title = link("Puzzle 1")
        XCTAssertTrue(title.waitForExistence(timeout: 30))
        sleep(2)

        // A puzzle row's title and its picture
        title.press(forDuration: 1.2)
        XCTAssertTrue(menuShown(), "menu on the puzzle's title")
        XCTAssertTrue(app.buttons["Open"].exists && app.buttons["Share…"].exists)
        shot("ios-puzzle-row")
        dismissMenu()

        let picture = app.webViews.images.matching(NSPredicate(format: "label CONTAINS %@", "Puzzle 1 - puzzle image")).firstMatch
        middle(of: picture).press(forDuration: 1.2)
        XCTAssertTrue(menuShown(), "menu on the puzzle's picture")
        shot("ios-puzzle-picture")
        dismissMenu()

        // Copy Link: the walk's runner checks the pasteboard from the host (xcrun simctl pbpaste)
        title.press(forDuration: 1.2)
        XCTAssertTrue(menuShown())
        app.buttons["Copy Link"].tap()
        sleep(1)

        // A scroll that starts on a link: no menu, the page scrolls
        let another = link("Puzzle 2")
        another.press(forDuration: 0.1, thenDragTo: app.tabBars.firstMatch)
        XCTAssertFalse(menuShown(), "no menu on a scroll")
        app.swipeDown()
        sleep(1)

        // A tap still opens the page
        link("Puzzle 1").tap()
        let player = link("Admin User")
        let opened = player.waitForExistence(timeout: 30)
        shot("ios-tap-opens")
        XCTAssertTrue(opened, "the puzzle page opened")
        sleep(2)

        // Text outside links stays selectable
        let text = app.webViews.staticTexts["Fastest"].firstMatch
        if text.exists {
            text.press(forDuration: 1.2)
            sleep(1)
            XCTAssertFalse(menuShown(), "text gets the selection, not the link menu")
            shot("ios-text-selection")
            app.webViews.firstMatch.tap()
        }

        // A player's name: Share… then Open
        for _ in 0..<4 where !player.isHittable {
            app.webViews.firstMatch.swipeUp()
        }
        player.press(forDuration: 1.2)
        XCTAssertTrue(menuShown(), "menu on a player's name")
        shot("ios-player-link")
        app.buttons["Share…"].tap()
        sleep(2)
        shot("ios-share-sheet")
        // Away from the share sheet: a tap above it closes it
        app.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.15)).tap()
        sleep(2)
        player.press(forDuration: 1.2)
        XCTAssertTrue(menuShown())
        app.buttons["Open"].tap()
        XCTAssertTrue(app.webViews.staticTexts["Admin User"].firstMatch.waitForExistence(timeout: 30))
        sleep(2)
        shot("ios-open-player")
    }

    /// A popular row of the puzzle list adds its own actions (`data-native-link-menu-actions`): Add a solve and
    /// Stopwatch between Open and Copy Link - on its name and on the rest of the row (the name's link is stretched over
    /// it); Stopwatch opens it. `MSP_WALK_PUZZLE`: a row's name on another server than the fixtures'
    func testAPopularRowOffersItsActions() throws {
        app.tabBars.buttons["Puzzles"].tap()
        let title = link(environment["MSP_WALK_PUZZLE"] ?? "Puzzle 1")
        XCTAssertTrue(title.waitForExistence(timeout: 30))
        for _ in 0..<6 where !title.isHittable {
            app.webViews.firstMatch.swipeUp()
        }
        sleep(2)

        title.press(forDuration: 1.2)
        XCTAssertTrue(menuShown(), "menu on the row's name")
        for item in ["Open", "Add a solve", "Stopwatch", "Copy Link", "Share…"] {
            XCTAssertTrue(app.buttons[item].exists, item)
        }
        shot("ios-popular-row-actions")
        dismissMenu()

        // The row's figures under the name: the stretched link, the same menu
        title.coordinate(withNormalizedOffset: CGVector(dx: 0.3, dy: 3.2)).press(forDuration: 1.2)
        XCTAssertTrue(menuShown(), "menu on the row's figures")
        XCTAssertTrue(app.buttons["Stopwatch"].exists)
        shot("ios-popular-row-figures")
        app.buttons["Stopwatch"].tap()
        // A member gets the stopwatch, a guest the sign-in sheet - where the ⋯ menu's Stopwatch goes
        let next = app.webViews.buttons.matching(NSPredicate(format: "label IN %@", ["Start", "Sign in"])).firstMatch
        XCTAssertTrue(next.waitForExistence(timeout: 30), "Stopwatch opened its page")
        sleep(1)
        shot("ios-popular-row-stopwatch")
    }

    /// A button styled link and a tab of the tab bar: no menu. A long press on a link without the menu is still a tap
    /// when the finger lifts (WebKit, before this change too) - the button opens its page
    func testButtonsAndTabsGetNoMenu() throws {
        app.tabBars.buttons["Puzzles"].tap()
        let button = app.webViews.links.matching(NSPredicate(format: "label CONTAINS %@", "What next")).firstMatch
        XCTAssertTrue(button.waitForExistence(timeout: 30))
        sleep(2)
        app.tabBars.buttons["Home"].press(forDuration: 1.2)
        XCTAssertFalse(menuShown(), "no menu on a tab")
        app.tabBars.buttons["Puzzles"].tap()
        sleep(1)
        button.press(forDuration: 1.2)
        XCTAssertFalse(menuShown(), "no menu on a button")
        shot("ios-button-no-menu")
    }

    /// A row's picture takes no touch of its own: the name's link is stretched over it, a tap there opens the puzzle
    func testATapOnAPictureInsideALinkOpensIt() throws {
        app.tabBars.buttons["Puzzles"].tap()
        let picture = app.webViews.images.matching(NSPredicate(format: "label CONTAINS %@", "Puzzle 1 - puzzle image")).firstMatch
        XCTAssertTrue(picture.waitForExistence(timeout: 30))
        sleep(2)
        middle(of: picture).tap()
        XCTAssertTrue(link("Admin User").waitForExistence(timeout: 30), "the puzzle page opened")
    }

    /// A link the path configuration switches off (the events page's "Sign in" for a guest): no menu, nothing lifted,
    /// no press tint left behind
    func testALinkToARefusedUrlGetsNothing() throws {
        if !app.navigationBars.buttons["Sign in"].firstMatch.waitForExistence(timeout: 20) {
            app.tabBars.buttons["Me"].tap()
            let logOut = app.webViews.links.containing(NSPredicate(format: "label CONTAINS[c] %@", "Log out")).firstMatch
            XCTAssertTrue(logOut.waitForExistence(timeout: 60))
            for _ in 0..<6 where !logOut.isHittable {
                app.webViews.firstMatch.swipeUp()
            }
            logOut.tap()
            XCTAssertTrue(app.navigationBars.buttons["Sign in"].firstMatch.waitForExistence(timeout: 30), "signed out")
        }
        app.tabBars.buttons["Community"].tap()
        // Shown once the nightly job has counted a coming event (myspeedpuzzling:recalculate-community-stats)
        let events = app.webViews.links.matching(NSPredicate(format: "label CONTAINS 'upcoming event'")).firstMatch
        XCTAssertTrue(events.waitForExistence(timeout: 30))
        sleep(1)
        events.tap()
        let signIn = app.webViews.links.matching(NSPredicate(format: "label == %@", "Sign in")).firstMatch
        // A guest's star shows "Sign in to follow events and series. Sign in" - a plain link to the sign-in
        let star = link("Follow Harbor Jigsaw Nights")
        XCTAssertTrue(star.waitForExistence(timeout: 30))
        sleep(1)
        star.tap()
        XCTAssertTrue(signIn.waitForExistence(timeout: 10), "the note's Sign in link")
        for _ in 0..<6 where !signIn.isHittable {
            app.webViews.firstMatch.swipeUp()
        }
        sleep(1)
        shot("ios-refused-url-before")
        signIn.press(forDuration: 1.2)
        XCTAssertFalse(menuShown(), "no menu on a link to the sign-in")
        sleep(2)
        shot("ios-refused-url")
    }

    /// Another site's link (the menu sheet's Instagram): the menu, and Open goes where a tap goes
    func testAnExternalLinkGetsTheMenu() throws {
        let menu = app.navigationBars.buttons["More"].firstMatch
        XCTAssertTrue(menu.waitForExistence(timeout: 30))
        menu.tap()
        let instagram = link("Instagram")
        XCTAssertTrue(instagram.waitForExistence(timeout: 30))
        for _ in 0..<6 where !instagram.isHittable {
            app.webViews.firstMatch.swipeUp()
        }
        instagram.press(forDuration: 1.2)
        XCTAssertTrue(menuShown(), "menu on an external link")
        shot("ios-external-link")
        app.buttons["Open"].tap()
        sleep(3)
        shot("ios-external-open")
    }

    func testTheSignOutLinkGetsNoMenu() throws {
        try XCTSkipUnless(environment["MSP_WALK_EMAIL"] != nil && environment["MSP_WALK_PASSWORD"] != nil, "Needs an account")
        let signIn = app.navigationBars.buttons["Sign in"].firstMatch
        if signIn.waitForExistence(timeout: 30) {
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
        sleep(4)
        app.tabBars.buttons["Me"].tap()
        let logOut = app.webViews.links.containing(NSPredicate(format: "label CONTAINS[c] %@", "Log out")).firstMatch
        XCTAssertTrue(logOut.waitForExistence(timeout: 60))
        sleep(2)
        for _ in 0..<6 where !logOut.isHittable {
            app.webViews.firstMatch.swipeUp()
        }
        logOut.press(forDuration: 1.2)
        XCTAssertFalse(menuShown(), "no menu on Log out")
        shot("ios-logout-no-menu")
        // Still signed in: the long press did not sign out
        XCTAssertFalse(app.navigationBars.buttons["Sign in"].firstMatch.exists)
    }

    private func link(_ label: String) -> XCUIElement {
        app.webViews.links.matching(NSPredicate(format: "label == %@", label)).firstMatch
    }

    /// Where a finger lands: what lies over the element gets the touch
    private func middle(of element: XCUIElement) -> XCUICoordinate {
        element.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.5))
    }

    private func menuShown() -> Bool {
        app.buttons["Copy Link"].waitForExistence(timeout: 2)
    }

    private func dismissMenu() {
        app.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.06)).tap()
        sleep(1)
    }

    private func shot(_ name: String) {
        let screenshot = app.screenshot()
        let attachment = XCTAttachment(screenshot: screenshot)
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
        if let directory = environment["MSP_WALK_SCREENSHOTS"] {
            try? screenshot.pngRepresentation.write(to: URL(fileURLWithPath: directory).appendingPathComponent("\(name).png"))
        }
    }
}
