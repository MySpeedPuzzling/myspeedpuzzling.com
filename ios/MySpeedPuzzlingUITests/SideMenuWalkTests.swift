import XCTest

/// The menu that lies under the page (docs/features/mobile-apps/native-chrome.md "The menu under the card") on the real
/// site: a build with `MSP_SIDE_MENU=YES` against a site with `SIDE_MENU_IOS=everybody`, signed out, in English. CI has
/// neither and skips it: `TEST_RUNNER_MSP_SITE_TESTS=1 TEST_RUNNER_MSP_SIDE_MENU_WALK=1 xcodebuild …
/// -only-testing:MySpeedPuzzlingUITests/SideMenuWalkTests test`; `MSP_WALK_SCREENSHOTS`: a folder for the pictures
final class SideMenuWalkTests: XCTestCase {
    private var app: XCUIApplication!
    private let environment = ProcessInfo.processInfo.environment

    override func setUpWithError() throws {
        try XCTSkipUnless(environment["MSP_SITE_TESTS"] == "1" && environment["MSP_SIDE_MENU_WALK"] == "1", "Needs the site and a build with the menu")
        continueAfterFailure = false
        app = XCUIApplication()
        app.launch()
        XCTAssertTrue(app.tabBars.firstMatch.waitForExistence(timeout: 60))
        openTab("Puzzles")
        XCTAssertTrue(menuButton.waitForExistence(timeout: 30), "the ☰ is in the bar")
        // The menu's page loads 4 s after the first ☰
        sleep(6)
    }

    func testTheButtonOpensItAndThePageBesideClosesIt() {
        XCTAssertLessThan(menuButton.frame.midX, app.frame.midX, "the ☰ is on the left")
        shot("menu-0-closed")
        menuButton.tap()
        XCTAssertTrue(isOpen(), "open")
        shot("menu-1-open")
        XCTAssertTrue(line("Events").isHittable)
        XCTAssertFalse(app.tabBars.firstMatch.exists, "VoiceOver finds the menu only")

        page.tap()
        XCTAssertTrue(isClosed(), "closed by a tap on the page")
        XCTAssertTrue(app.navigationBars.firstMatch.isHittable)
        shot("menu-2-closed-again")
    }

    func testAFingerMovesIt() {
        let middle = at(0.3, 0.75)
        middle.press(forDuration: 0.05, thenDragTo: at(0.95, 0.75), withVelocity: .default, thenHoldForDuration: 0)
        XCTAssertTrue(isOpen(), "dragged open")
        at(0.9, 0.5).press(forDuration: 0.05, thenDragTo: at(0.2, 0.5), withVelocity: .default, thenHoldForDuration: 0)
        XCTAssertTrue(isClosed(), "dragged closed")

        // A short, slow way falls back
        middle.press(forDuration: 0.05, thenDragTo: at(0.5, 0.75), withVelocity: .slow, thenHoldForDuration: 0.5)
        XCTAssertTrue(isClosed(), "a short way falls back")
    }

    func testScrollingStaysScrolling() {
        let heading = app.webViews.staticTexts["Puzzle database"].firstMatch
        XCTAssertTrue(heading.waitForExistence(timeout: 10))
        let before = heading.frame.minY
        // Slanted, as a thumb does it
        at(0.4, 0.8).press(forDuration: 0.05, thenDragTo: at(0.55, 0.35), withVelocity: .default, thenHoldForDuration: 0)
        XCTAssertTrue(isClosed(), "a slanted scroll does not open it")
        sleep(1)
        XCTAssertLessThan(heading.frame.minY, before - 50, "the page scrolled")
    }

    /// The row of filters is wider than the screen: a finger there moves the row, never the menu
    func testARowThatSlidesSidewaysKeepsItsFinger() {
        let pill = app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label == %@", "Pieces")).firstMatch
        XCTAssertTrue(pill.waitForExistence(timeout: 10))
        let before = pill.frame.minX
        let start = pill.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: 0.5))
        start.press(forDuration: 0.05, thenDragTo: start.withOffset(CGVector(dx: -120, dy: 0)), withVelocity: .default, thenHoldForDuration: 0)
        sleep(1)
        XCTAssertLessThan(pill.frame.minX, before - 20, "the row moved")
        let back = at(0.3, pill.frame.midY / app.frame.height)
        back.press(forDuration: 0.05, thenDragTo: back.withOffset(CGVector(dx: 200, dy: 0)), withVelocity: .default, thenHoldForDuration: 0)
        XCTAssertTrue(isClosed(), "the menu stayed closed")
        shot("menu-row")
    }

    func testALineOpensItsPageUnderTheCard() {
        menuButton.tap()
        XCTAssertTrue(isOpen())
        line("Events").tap()
        XCTAssertTrue(isClosed(), "the card came back")
        shot("menu-3-page")
        XCTAssertTrue(app.navigationBars.buttons["BackButton"].firstMatch.waitForExistence(timeout: 15), "a page inside the tab")
        XCTAssertFalse(menuButton.exists, "no ☰ on a page further inside")
        sleep(2)
        shot("menu-4-page-loaded")

        // The edge swipe is Back there, not the menu
        at(0.0, 0.5).press(forDuration: 0.05, thenDragTo: at(0.9, 0.5))
        XCTAssertTrue(menuButton.waitForExistence(timeout: 10), "back on the tab's first page")
        XCTAssertTrue(isClosed())
    }

    func testTheMenuScrollsToItsEnd() {
        menuButton.tap()
        XCTAssertTrue(isOpen())
        let last = line("Data deletion")
        for _ in 0..<5 where !(last.exists && last.isHittable) {
            at(0.4, 0.8).press(forDuration: 0.05, thenDragTo: at(0.4, 0.25))
            sleep(1)
        }
        shot("menu-5-end")
        XCTAssertTrue(last.isHittable, "the last lines can be reached")
        XCTAssertTrue(isOpen(), "scrolling did not close it")
    }

    func testWhichPagesHaveTheButton() {
        for tab in ["Home", "Community", "Me"] {
            openTab(tab)
            XCTAssertTrue(menuButton.waitForExistence(timeout: 30), "☰ on \(tab)")
            shot("menu-tab-\(tab)")
        }
        openTab("Add")
        sleep(5)
        XCTAssertFalse(menuButton.exists, "none on Add")
        shot("menu-tab-Add")
        at(0.3, 0.6).press(forDuration: 0.05, thenDragTo: at(0.95, 0.6))
        XCTAssertTrue(isClosed(), "and no finger opens it there")
    }

    // MARK: -

    private var menuButton: XCUIElement { app.navigationBars.buttons["Open navigation menu"].firstMatch }
    private var page: XCUIElement { app.descendants(matching: .any)["side-menu-close"].firstMatch }

    private func line(_ label: String) -> XCUIElement { app.webViews.links[label].firstMatch }

    private func openTab(_ name: String) { app.tabBars.buttons[name].firstMatch.tap() }

    private func isOpen() -> Bool {
        guard page.waitForExistence(timeout: 3) else { return false }
        usleep(600_000)
        return page.exists && !app.tabBars.firstMatch.exists
    }

    private func isClosed() -> Bool {
        guard app.tabBars.firstMatch.waitForExistence(timeout: 3) else { return false }
        usleep(600_000)
        return app.tabBars.firstMatch.exists && !page.exists
    }

    private func at(_ x: CGFloat, _ y: CGFloat) -> XCUICoordinate {
        app.coordinate(withNormalizedOffset: CGVector(dx: x, dy: y))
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
