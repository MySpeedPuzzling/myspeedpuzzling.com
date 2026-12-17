import XCTest

/// Back over unsaved text (LeaveGuardComponent.swift, native-chrome.md "Back over unsaved text") on Edit profile. Needs a
/// site with a player to sign in (MSP_WALK_EMAIL, MSP_WALK_PASSWORD, as MeTabWalkTests); nothing is saved
final class LeaveGuardWalkTests: XCTestCase {
    private let app = XCUIApplication()

    override func setUpWithError() throws {
        try XCTSkipIf(ProcessInfo.processInfo.environment["MSP_WALK_EMAIL"] == nil, "Needs a player to sign in")
        continueAfterFailure = false
        app.launch()
        signInIfNeeded(app)
        app.tabBars.buttons["Me"].tap()
        link("Settings").tap()
        link("Edit profile").tap()
        XCTAssertTrue(city.waitForExistence(timeout: 90))
        sleep(3)
    }

    func testBackAsksOnlyOverUnsavedText() {
        type("x")
        shot("1-typed")
        back.tap()
        XCTAssertTrue(keep.waitForExistence(timeout: 5), "Back asks")
        sleep(1)
        shot("2-asked")
        keep.tap()
        sleep(1)
        XCTAssertNotEqual(city.value as? String, "Brno", "Keep editing keeps the text")

        back.tap()
        XCTAssertTrue(discard.waitForExistence(timeout: 5), "Back asks again")
        sleep(1)
        discard.tap()
        XCTAssertTrue(link("Privacy").waitForExistence(timeout: 10), "Discard goes back to Settings")
        sleep(2)
        shot("3-left")
    }

    func testTheSwipeAsksToo() {
        type("x")
        swipeBack()
        XCTAssertTrue(keep.waitForExistence(timeout: 5), "the swipe asks")
        sleep(1)
        shot("4-swiped")
        keep.tap()
        sleep(1)
        XCTAssertTrue(city.exists)
        // The long press of Back offers the screens below: never past the question
        back.press(forDuration: 1.5)
        sleep(1)
        shot("5-long-press")
        for item in app.descendants(matching: .any).matching(NSPredicate(format: "label == 'Settings'")).allElementsBoundByIndex
            where item.isHittable && item.elementType == .button {
            item.tap()
        }
        sleep(2)
        XCTAssertTrue(city.exists || keep.exists, "a long press of Back left the unsaved text")
    }

    func testASecondTapOnMeLeavesTheSwipeWorking() {
        type("x")
        // Me always opens its menu, no question there (native-chrome.md "Me always opens the menu")
        app.tabBars.buttons["Me"].tap()
        XCTAssertTrue(link("Settings").waitForExistence(timeout: 10))
        sleep(2)
        link("Settings").tap()
        link("Privacy").tap()
        sleep(3)
        swipeBack()
        XCTAssertTrue(link("Edit profile").waitForExistence(timeout: 5), "the swipe works on the next pages")
        sleep(2)
        shot("6-swipe-after-me")
    }

    func testAnUntouchedPageLeavesAtOnce() {
        swipeBack()
        XCTAssertTrue(link("Privacy").waitForExistence(timeout: 5), "the swipe leaves")
        sleep(2)
        link("Edit profile").tap()
        XCTAssertTrue(city.waitForExistence(timeout: 20))
        sleep(2)
        back.tap()
        XCTAssertTrue(link("Privacy").waitForExistence(timeout: 5), "Back leaves")
        // Text typed and discarded on the page itself: the swipe is the stack's again
        sleep(2)
        link("Edit profile").tap()
        XCTAssertTrue(city.waitForExistence(timeout: 20))
        sleep(2)
        type("x")
        app.webViews.buttons["Discard"].firstMatch.tap()
        sleep(1)
        swipeBack()
        XCTAssertTrue(link("Privacy").waitForExistence(timeout: 5), "the swipe leaves after Discard")
    }

    // "Where you live" of the made-up player (Brno); the country and time zone pickers have hidden text fields of their own
    private var city: XCUIElement { app.webViews.textFields.matching(NSPredicate(format: "value CONTAINS 'Brno'")).firstMatch }
    private var keep: XCUIElement { app.webViews.buttons["Keep editing"].firstMatch }
    private var discard: XCUIElement { app.webViews.buttons.matching(NSPredicate(format: "label == 'Discard'")).allElementsBoundByIndex.last { $0.isHittable } ?? app.webViews.buttons["Discard"].firstMatch }
    private var back: XCUIElement {
        app.navigationBars.buttons.matching(NSPredicate(format: "identifier == 'BackButton' OR label == 'Back'")).firstMatch
    }

    private func link(_ text: String) -> XCUIElement {
        let link = app.webViews.links.matching(NSPredicate(format: "label CONTAINS %@", text)).firstMatch
        _ = link.waitForExistence(timeout: 90)
        return link
    }

    private func type(_ text: String) {
        city.tap()
        city.typeText(text)
        app.webViews.staticTexts.firstMatch.tap()
        sleep(1)
    }

    private func swipeBack() {
        let edge = app.coordinate(withNormalizedOffset: CGVector(dx: 0, dy: 0.5))
        edge.press(forDuration: 0.05, thenDragTo: app.coordinate(withNormalizedOffset: CGVector(dx: 0.9, dy: 0.5)))
    }

    private func shot(_ name: String) {
        let picture = XCTAttachment(screenshot: app.screenshot())
        picture.name = name
        picture.lifetime = .keepAlways
        add(picture)
        if let dir = ProcessInfo.processInfo.environment["MSP_SHOTS"] {
            try? app.screenshot().pngRepresentation.write(to: URL(fileURLWithPath: "\(dir)/back-\(name).png"))
        }
    }
}
