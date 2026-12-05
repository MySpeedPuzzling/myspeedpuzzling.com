import XCTest
@testable import MySpeedPuzzling

/// Jan's F6/F7 (2026-12-05): the loading state of a web screen - white, the A-sweep logo after a moment, a blank screen's page fading in.
final class LoadingStateTests: XCTestCase {
    func testAPageFadesInOnlyWhereTheScreenWasBlank() {
        XCTAssertTrue(LoadingState.fades(screenshotHasPage: false, refreshing: false, reduceMotion: false),
                      "a pushed page, or the Add tab's re-tap, arriving on the blank screen")
        XCTAssertFalse(LoadingState.fades(screenshotHasPage: true, refreshing: false, reduceMotion: false),
                       "Back: the screenshot of the page left is on screen until the page is there")
        XCTAssertFalse(LoadingState.fades(screenshotHasPage: false, refreshing: true, reduceMotion: false),
                       "pull to refresh: the page stays visible")
        XCTAssertFalse(LoadingState.fades(screenshotHasPage: false, refreshing: false, reduceMotion: true),
                       "Reduce Motion: the page is there at once")
    }

    /// The same numbers as Android's PageLoading.kt: a fast page shows no spinner, the fade stays short
    @MainActor
    func testTheSpinnerWaitsAndTheFadeIsShort() {
        XCTAssertEqual(LoadingState.spinnerDelay, 0.4)
        XCTAssertEqual(LoadingState.fadeDuration, 0.15)
    }

    /// A-sweep ships in the app: one lap a second in 24 frames of 64 pt at 3x (shown at 52 pt), the still logo for Reduce Motion
    @MainActor
    func testTheLoadingLogoIsInTheApp() throws {
        let animation = try XCTUnwrap(LoadingSweepView.animation, "LoadingSweep.apng missing from the bundle or unreadable")
        XCTAssertEqual(animation.frames.count, 24)
        XCTAssertEqual(animation.duration, 1, accuracy: 0.05)
        XCTAssertEqual(animation.frames[0].size, CGSize(width: 64, height: 64))
        XCTAssertNotNil(LoadingSweepView.still, "LoadingSweepStatic.png missing from the bundle")
    }
}
