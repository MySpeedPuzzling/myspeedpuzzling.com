import XCTest
@testable import MySpeedPuzzling

/// Review R1-2: the page under the iOS 26+ glass tab bar sees the viewport it had when it ended above the bar.
final class GlassTabBarTests: XCTestCase {
    func testTheBarCoversTheStripFromItsTopEdgeDown() {
        XCTAssertEqual(GlassTabBar.overlap(barTop: 791, barHeight: 83, viewHeight: 874), 83)
        XCTAssertEqual(GlassTabBar.overlap(barTop: 874, barHeight: 83, viewHeight: 874), 0)
        XCTAssertEqual(GlassTabBar.overlap(barTop: 900, barHeight: 83, viewHeight: 874), 0, "a bar moved off screen covers nothing")
    }

    /// Before the first layout pass the bar's frame is `.zero`: that must not put the whole page behind the inset
    func testABarNotLaidOutYetCoversNothing() {
        XCTAssertEqual(GlassTabBar.overlap(barTop: 0, barHeight: 0, viewHeight: 874), 0)
        XCTAssertEqual(GlassTabBar.overlap(barTop: 791, barHeight: 83, viewHeight: 0), 0, "a screen without a size yet")
        // Never more than the bar itself, whatever the frames say mid-layout
        XCTAssertEqual(GlassTabBar.overlap(barTop: 0, barHeight: 83, viewHeight: 874), 83)
    }

    func testEnvSafeAreaNeverCountsTheBarTwice() {
        // iOS 26.1 reported the whole strip (bar + home indicator) as safe area on top of the obscured inset
        XCTAssertEqual(GlassTabBar.safeAreaBottom(reported: 83, obscured: 83), 0)
        // A sheet: nothing obscured, the home indicator stays
        XCTAssertEqual(GlassTabBar.safeAreaBottom(reported: 34, obscured: 0), 34)
        // A WebKit that already leaves it out (27.2)
        XCTAssertEqual(GlassTabBar.safeAreaBottom(reported: 0, obscured: 83), 0)
    }

    func testTheExtendedLayoutIsOnlyForTheGlassBar() {
        if #available(iOS 26.0, *) {
            XCTAssertEqual(GlassTabBar.extendedEdges, .bottom)
        } else {
            XCTAssertEqual(GlassTabBar.extendedEdges, [])
        }
    }
}
