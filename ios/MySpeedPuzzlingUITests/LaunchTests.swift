import XCTest

/// Smoke test run in CI: the app starts and shows the five native tabs.
final class LaunchTests: XCTestCase {
    func testAppLaunchesWithFiveTabs() {
        let app = XCUIApplication()
        app.launch()

        let tabBar = app.tabBars.firstMatch
        XCTAssertTrue(tabBar.waitForExistence(timeout: 10))
        XCTAssertEqual(tabBar.buttons.count, 5)
    }
}
