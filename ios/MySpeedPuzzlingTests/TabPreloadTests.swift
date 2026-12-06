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

    func testInTheBackgroundItWaitsForTheForeground() {
        // Review of #626: a search open at launch, then Home pressed - the held preload went for good; it waits now
        XCTAssertEqual(TabPreload.step(started: false, inBackground: true, presenting: false), .wait)
        XCTAssertEqual(TabPreload.step(started: false, inBackground: true, presenting: true), .wait)
        XCTAssertEqual(TabPreload.step(started: false, inBackground: false, presenting: false), .load)
    }

    func testTheTabsComeOneByOneAfterAWait() {
        // A wait re-checks the same tab; a load (or a tab left alone) gives the next one its 0.6 s - so the three never
        // load at once when the screen closes
        XCTAssertEqual(TabPreload.delay(after: .wait), TabPreload.presentedRecheck)
        XCTAssertEqual(TabPreload.delay(after: .load), TabPreload.spacing)
        XCTAssertEqual(TabPreload.delay(after: .skip), TabPreload.spacing)
    }
}
