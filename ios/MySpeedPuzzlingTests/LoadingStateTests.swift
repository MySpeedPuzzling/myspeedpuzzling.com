import XCTest
@testable import MySpeedPuzzling

/// Jan's F6/F7/F13 (2026-12-05): the loading state of a web screen - white, the A-sweep logo after a moment (fading in,
/// then staying a minimum), a blank screen's page fading in.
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

    /// F13: which renders fade in - only one that lands on a blank screen
    func testWhichRenderArrivesOnABlankScreen() {
        XCTAssertTrue(LoadingState.arrivesOnBlank(loadStartedOnBlank: true, pageOnScreen: false, screenshotHasPage: false),
                      "a push: the load started over Hotwire's empty screenshot")
        XCTAssertFalse(LoadingState.arrivesOnBlank(loadStartedOnBlank: false, pageOnScreen: false, screenshotHasPage: true),
                       "Back with a request: the screenshot of the page left is on screen")
        XCTAssertFalse(LoadingState.arrivesOnBlank(loadStartedOnBlank: nil, pageOnScreen: false, screenshotHasPage: true),
                       "Back from the page cache: no load, the copy replaces the screenshot")
        XCTAssertFalse(LoadingState.arrivesOnBlank(loadStartedOnBlank: nil, pageOnScreen: true, screenshotHasPage: false),
                       "a refresh of the page on screen (stage B's morph)")
        XCTAssertTrue(LoadingState.arrivesOnBlank(loadStartedOnBlank: true, pageOnScreen: true, screenshotHasPage: false),
                      "the Add tab's re-tap: a reload in place under an empty screenshot (F7)")
        XCTAssertTrue(LoadingState.arrivesOnBlank(loadStartedOnBlank: nil, pageOnScreen: false, screenshotHasPage: false),
                      "a new screen's first render without a load of its own")
    }

    /// F13: the logo never over Hotwire's screenshot of a page (Back) nor under pull to refresh
    func testTheLogoShowsOnlyOverABlankScreen() {
        XCTAssertTrue(LoadingState.showsLogo(screenshotHasPage: false, refreshing: false), "a new screen, white")
        XCTAssertFalse(LoadingState.showsLogo(screenshotHasPage: true, refreshing: false),
                       "Back: the screenshot of the page left is the loading state")
        XCTAssertFalse(LoadingState.showsLogo(screenshotHasPage: false, refreshing: true), "pull to refresh spins already")
    }

    /// F13: a page arriving while the logo is still under 10 % takes it away at once; a shown logo stays its minimum,
    /// measured from the moment it counts as shown
    func testAPageWaitsOnlyForALogoThatIsShown() {
        XCTAssertFalse(LoadingState.logoShown(sinceLogoStarted: nil, reduceMotion: false), "a fast page: no logo")
        XCTAssertFalse(LoadingState.logoShown(sinceLogoStarted: 0.05, reduceMotion: false), "still under 10 %")
        XCTAssertTrue(LoadingState.logoShown(sinceLogoStarted: 0.06, reduceMotion: false))
        XCTAssertTrue(LoadingState.logoShown(sinceLogoStarted: 0, reduceMotion: true), "Reduce Motion: the still logo at once")

        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: nil, reduceMotion: false), 0, "a fast page: no wait")
        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: 0.03, reduceMotion: false), 0, "unseen: it goes at once")
        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: 0.06, reduceMotion: false), 0.4, accuracy: 0.001,
                       "just shown: the whole minimum")
        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: 0.26, reduceMotion: false), 0.2, accuracy: 0.001)
        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: 0.46, reduceMotion: false), 0, accuracy: 0.001)
        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: 2, reduceMotion: false), 0, "a slow page: at once")
        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: 0.05, reduceMotion: true), 0.35, accuracy: 0.001)
        XCTAssertEqual(LoadingState.revealHold(sinceLogoStarted: 0.4, reduceMotion: true), 0)
    }

    /// The same numbers as Android's PageLoading.kt (docs/features/mobile-apps/native-chrome.md "Loading state": with
    /// the 0.8 s delay every measured iOS push and ~4 in 5 of Android's never start the logo, 2026-12-05)
    func testTheNumbers() {
        XCTAssertEqual(LoadingState.logoDelay, 0.8)
        XCTAssertEqual(LoadingState.logoFadeIn, 0.25)
        XCTAssertEqual(LoadingState.logoCommit, 0.06)
        XCTAssertEqual(LoadingState.logoMinVisible, 0.4)
        XCTAssertEqual(LoadingState.fadeDuration, 0.15)
    }

    /// Up to the commit point the ease-in curve keeps the logo under 10 % opacity
    @MainActor
    func testTheLogoIsUnseenUntilTheCommitPoint() {
        XCTAssertEqual(LoadingState.logoCurve.controlPoint1, CGPoint(x: 0.42, y: 0))
        XCTAssertEqual(LoadingState.logoCurve.controlPoint2, CGPoint(x: 1, y: 1))
        XCTAssertLessThan(Self.easeIn(LoadingState.logoCommit / LoadingState.logoFadeIn), 0.1)
        XCTAssertGreaterThan(Self.easeIn(LoadingState.logoCommit / LoadingState.logoFadeIn), 0.05, "not later than needed")
    }

    /// cubic-bezier(0.42, 0, 1, 1): the opacity at a fraction of the time (bisection on the curve's parameter)
    static func easeIn(_ time: Double) -> Double {
        func x(_ s: Double) -> Double { 3 * (1 - s) * (1 - s) * s * 0.42 + 3 * (1 - s) * s * s + s * s * s }
        var low = 0.0, high = 1.0
        for _ in 0..<60 {
            let mid = (low + high) / 2
            if x(mid) < time { low = mid } else { high = mid }
        }
        let s = (low + high) / 2
        return 3 * (1 - s) * s * s + s * s * s
    }

    /// A-sweep ships in the app: one lap a second in 24 frames of 64 pt at 3x (shown at 52 pt), the still logo for Reduce Motion
    @MainActor
    func testTheLoadingLogoIsInTheApp() throws {
        for picture in [LoadingSweepView.light, LoadingSweepView.dark] {
            let animation = try XCTUnwrap(picture.animation, "the moving logo is missing from the bundle or unreadable")
            XCTAssertEqual(animation.frames.count, 24)
            XCTAssertEqual(animation.duration, 1, accuracy: 0.05)
            XCTAssertEqual(animation.frames[0].size, CGSize(width: 64, height: 64))
            XCTAssertNotNil(picture.still, "the still logo is missing from the bundle")
        }
    }
}
