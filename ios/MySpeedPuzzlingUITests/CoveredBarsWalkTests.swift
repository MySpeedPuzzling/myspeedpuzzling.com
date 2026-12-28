import XCTest

/// One dark over page and bars (CoveredBars.swift): a walk by hand, filmed from outside, MSP_BARS_WALK=1
final class CoveredBarsWalkTests: XCTestCase {
    private let environment = ProcessInfo.processInfo.environment
    private let app = XCUIApplication()

    override func setUpWithError() throws {
        try XCTSkipUnless(environment["MSP_BARS_WALK"] == "1", "A walk by hand: MSP_BARS_WALK=1")
        continueAfterFailure = false
    }

    private func shot(_ name: String) {
        guard let folder = environment["MSP_WALK_SCREENSHOTS"] else { return }
        try? XCUIScreen.main.screenshot().pngRepresentation.write(to: URL(fileURLWithPath: folder).appendingPathComponent(name + ".png"))
        print("MOMENT \(name) \(Date().timeIntervalSince1970)")
    }

    private func at(_ y: CGFloat) -> XCUICoordinate { app.windows.firstMatch.coordinate(withNormalizedOffset: CGVector(dx: 0.5, dy: y)) }
    private func drag(_ from: CGFloat, _ to: CGFloat, hold: TimeInterval = 0.3) {
        at(from).press(forDuration: 0.05, thenDragTo: at(to), withVelocity: 500, thenHoldForDuration: hold)
    }

    private func openAResult(_ name: String) {
        let screen = app.windows.firstMatch.frame
        let row = app.webViews.links.matching(NSPredicate(format: "label MATCHES '.*[0-9]+:[0-9][0-9].*'")).allElementsBoundByIndex
            .first { $0.frame.midY > screen.height * 0.18 && $0.frame.midY < screen.height * 0.82 && $0.isHittable }
        XCTAssertNotNil(row, "no result to tap: \(name)")
        shot("\(name)-0-before")
        row?.tap()
        usleep(1_500_000)
        shot("\(name)-1-open")
    }

    private func closeAtTheTop(_ name: String) {
        // The page's dark closes the window. Not where the bar's buttons were: at the very top of a page the dark ends below them
        at(0.2).tap()
        usleep(1_500_000)
        shot("\(name)-2-closed")
    }

    func testAResultAtTheTopInTheMiddleAndAtTheEnd() {
        app.launch()
        XCTAssertTrue(app.navigationBars.buttons.firstMatch.waitForExistence(timeout: 30))
        sleep(3)
        app.tabBars.buttons["Community"].tap()
        let latest = app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH 'Latest times'")).firstMatch
        XCTAssertTrue(latest.waitForExistence(timeout: 20))
        latest.tap()
        sleep(4)
        openAResult("top"); closeAtTheTop("top")
        drag(0.8, 0.4); sleep(1)
        openAResult("middle")
        // Pulled a little and let go: it stays
        drag(0.62, 0.68); sleep(1)
        shot("middle-1b-pulled")
        closeAtTheTop("middle")
        for _ in 0..<14 { app.swipeUp(velocity: .fast) }
        sleep(2)
        openAResult("end"); closeAtTheTop("end")
    }
}
