import XCTest

/// The app on an iPad without the site: it starts, turns, and the five tabs can be tapped. Our own buttons come with a page:
/// IPadTests draws them. Run on CI's iPad simulators, which leaves the pictures with the run (ios.yml, ipad.md).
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

    @MainActor func testTheTabsStandInBothOrientations() {
        for (name, orientation) in [("portrait", UIDeviceOrientation.portrait), ("landscape", .landscapeLeft), ("portrait again", .portrait)] {
            XCUIDevice.shared.orientation = orientation
            XCTAssertTrue(app.buttons["Community"].firstMatch.waitForExistence(timeout: 20), name)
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
