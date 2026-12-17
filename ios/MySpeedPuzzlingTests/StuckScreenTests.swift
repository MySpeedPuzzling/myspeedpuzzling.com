import XCTest
@testable import MySpeedPuzzling

/// The stuck-screen watchdog's clock (StuckScreen.swift, crash-reporting.md "Stuck screen watchdog"): 30 s of a screen
/// in front without a page, counted only while it is in front and the app is active, reported once.
final class StuckScreenTests: XCTestCase {
    private let start = Date(timeIntervalSince1970: 1_000_000)

    /// Ticks once a second; `counting(second)` says whether the screen counted at that tick. The second it reported at.
    private func run(seconds: Int, counting: (Int) -> Bool, clock: inout StuckScreenClock) -> Int? {
        for second in 0...seconds {
            if clock.update(counting: counting(second), now: start.addingTimeInterval(TimeInterval(second))) {
                return second
            }
        }
        return nil
    }

    func testAScreenWithoutAPageIsReportedAfterThirtySecondsOnce() {
        var clock = StuckScreenClock()
        XCTAssertEqual(run(seconds: 60, counting: { _ in true }, clock: &clock), 30)
        XCTAssertTrue(clock.isFinished)
        XCTAssertFalse(clock.update(counting: true, now: start.addingTimeInterval(90)))
    }

    func testASlowPageThatRendersIsNeverReported() {
        var clock = StuckScreenClock()
        XCTAssertNil(run(seconds: 26, counting: { _ in true }, clock: &clock), "26 s on a slow phone connection")
        clock.finish()
        XCTAssertNil(run(seconds: 60, counting: { _ in true }, clock: &clock))
    }

    func testALoadOnAShownPageCountsFromItsStart() {
        // Back: the page was rendered once, its next load never answers
        var clock = StuckScreenClock()
        XCTAssertNil(run(seconds: 5, counting: { _ in true }, clock: &clock))
        clock.finish()
        clock.restart()
        XCTAssertEqual(clock.waited, 0)
        XCTAssertEqual(run(seconds: 60, counting: { _ in true }, clock: &clock), 30)
        // One report per screen
        clock.restart()
        XCTAssertNil(run(seconds: 60, counting: { _ in true }, clock: &clock))
    }

    func testTimeHiddenOrInTheBackgroundDoesNotCount() {
        var clock = StuckScreenClock()
        // 10 s in front, 100 s hidden (another tab, a sheet over it, the app in the background), then in front again
        XCTAssertEqual(run(seconds: 200, counting: { $0 < 10 || $0 >= 110 }, clock: &clock), 130)
    }

    func testASuspendedAppAddsNoTime() {
        var clock = StuckScreenClock()
        XCTAssertFalse(clock.update(counting: true, now: start))
        // No ticks for ten minutes (suspended), then a tick: at most one step counts
        XCTAssertFalse(clock.update(counting: true, now: start.addingTimeInterval(600)))
        XCTAssertEqual(clock.waited, StuckScreenClock.maxStep)
    }

    func testAScreenNeverInFrontIsNeverReported() {
        // A tab loaded in the background (TabPreload) whose page hangs: never shown, never counted
        var clock = StuckScreenClock()
        XCTAssertNil(run(seconds: 120, counting: { _ in false }, clock: &clock))
        XCTAssertEqual(clock.waited, 0)
    }
}
