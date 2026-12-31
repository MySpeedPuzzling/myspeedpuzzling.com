import XCTest

/// The app on an iPad without the site: the five tabs and our buttons in both orientations, and search opens and closes. Run on
/// CI's iPad simulators, which leaves the pictures with the run (ios.yml, docs/features/mobile-apps/ipad.md).
final class IPadLaunchTests: XCTestCase {
    private var app: XCUIApplication!

    @MainActor override func setUp() async throws {
        try XCTSkipUnless(UIDevice.current.userInterfaceIdiom == .pad, "An iPad only")
        continueAfterFailure = true
        XCUIDevice.shared.orientation = .portrait
        app = XCUIApplication()
        app.launch()
    }

    @MainActor override func tearDown() async throws {
        XCUIDevice.shared.orientation = .portrait
    }

    @MainActor func testTheTabsAndTheButtonsStandInBothOrientations() {
        for (name, orientation) in [("portrait", UIDeviceOrientation.portrait), ("landscape", .landscapeLeft), ("portrait again", .portrait)] {
            XCUIDevice.shared.orientation = orientation
            XCTAssertTrue(app.buttons["Search"].firstMatch.waitForExistence(timeout: 20), name)
            sleep(2)
            keepPicture(name)
            let window = app.windows.firstMatch.frame
            XCTAssertEqual(window.width > window.height, orientation == .landscapeLeft, "\(name): the window turns")
            for tab in ["Home", "Puzzles", "Add", "Community", "Me"] {
                let button = app.buttons[tab].firstMatch
                XCTAssertTrue(button.exists && button.isHittable, "\(name): the tab \(tab)")
            }
        }
    }

    @MainActor func testSearchOpensAndCloses() {
        let search = app.navigationBars.buttons["Search"].firstMatch
        XCTAssertTrue(search.waitForExistence(timeout: 20))
        search.tap()
        XCTAssertTrue(app.searchFields.firstMatch.waitForExistence(timeout: 10))
        sleep(2)
        keepPicture("search")
        let close = app.navigationBars.buttons.matching(NSPredicate(format: "label IN {'Close', 'Cancel'}")).firstMatch
        XCTAssertTrue(close.exists, "a way out")
        close.tap()
        XCTAssertTrue(app.searchFields.firstMatch.waitForNonExistence(timeout: 5))
    }

    @MainActor private func keepPicture(_ name: String) {
        let picture = XCTAttachment(screenshot: XCUIScreen.main.screenshot())
        picture.name = name
        picture.lifetime = .keepAlways
        add(picture)
        let tree = XCTAttachment(string: app.debugDescription)
        tree.name = "\(name) - elements"
        tree.lifetime = .keepAlways
        add(tree)
    }
}
