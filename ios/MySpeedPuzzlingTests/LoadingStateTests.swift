import XCTest
@testable import MySpeedPuzzling

/// Jan's F6/F7 (2026-12-05): the loading state of a web screen - white, a late brand spinner, the first page fading in.
final class LoadingStateTests: XCTestCase {
    func testOnlyTheFirstPageOfAScreenFadesIn() {
        XCTAssertTrue(LoadingState.fades(firstPage: true, reduceMotion: false), "a pushed page arriving on the blank screen")
        XCTAssertFalse(LoadingState.fades(firstPage: false, reduceMotion: false), "Back, a refresh: the page was there already")
        XCTAssertFalse(LoadingState.fades(firstPage: true, reduceMotion: true), "Reduce Motion: the page is there at once")
    }

    /// The same numbers as Android's PageLoading.kt: a fast page shows no spinner, the fade stays short
    @MainActor
    func testTheSpinnerWaitsAndTheFadeIsShort() {
        XCTAssertEqual(LoadingState.spinnerDelay, 0.4)
        XCTAssertEqual(LoadingState.fadeDuration, 0.15)
    }

    /// The site's primary, `$primary: #fe696a` (assets/styles/_variables.scss)
    @MainActor
    func testTheSpinnerIsTheBrandCoral() {
        var red: CGFloat = 0, green: CGFloat = 0, blue: CGFloat = 0, alpha: CGFloat = 0
        LoadingState.spinnerColor.getRed(&red, green: &green, blue: &blue, alpha: &alpha)
        XCTAssertEqual([red, green, blue].map { Int(($0 * 255).rounded()) }, [0xFE, 0x69, 0x6A])
    }
}
