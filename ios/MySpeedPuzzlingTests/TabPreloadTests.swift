import XCTest
@testable import MySpeedPuzzling

/// TabPreload: a hidden tab's first page never loads while the tab bar presents a screen (F19b - Hotwire's route of it
/// dismissed the search screen / the ☰ sheet opened right after the launch); it waits and loads once the screen is gone.
final class TabPreloadTests: XCTestCase {
    func testATabNotStartedLoads() {
        XCTAssertEqual(TabPreload.step(started: false, inBackground: false, presenting: false), .load)
    }

    func testItWaitsWhileAScreenIsPresented() {
        XCTAssertEqual(TabPreload.step(started: false, inBackground: false, presenting: true), .wait)
    }

    func testAHeldTabLoadsOnceTheScreenIsGone() {
        // The same tab checked again after the wait: the screen was closed meanwhile
        var presenting = true
        XCTAssertEqual(TabPreload.step(started: false, inBackground: false, presenting: presenting), .wait)
        presenting = false
        XCTAssertEqual(TabPreload.step(started: false, inBackground: false, presenting: presenting), .load)
    }

    func testAHeldTabThePlayerOpenedMeanwhileIsLeftAlone() {
        // Opened from the bar (or a link) while it waited: its stack is not empty any more
        XCTAssertEqual(TabPreload.step(started: true, inBackground: false, presenting: true), .skip)
        XCTAssertEqual(TabPreload.step(started: true, inBackground: false, presenting: false), .skip)
    }

    func testNothingLoadsInTheBackground() {
        XCTAssertEqual(TabPreload.step(started: false, inBackground: true, presenting: false), .skip)
        XCTAssertEqual(TabPreload.step(started: false, inBackground: true, presenting: true), .skip)
    }
}
