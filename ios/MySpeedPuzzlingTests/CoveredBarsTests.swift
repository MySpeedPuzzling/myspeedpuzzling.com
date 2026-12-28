import XCTest
@testable import MySpeedPuzzling

final class CoveredBarsTests: XCTestCase {
    func testACardTakesTheBottomBarsPlaceAtOnceAndGivesItBackLast() {
        XCTAssertEqual(CoveredBars.bottomBar(cover: .card, to: 1, seconds: 0.2), .gone)
        XCTAssertEqual(CoveredBars.bottomBar(cover: .card, to: 0, seconds: 0.18), .returns(after: 0.12, in: 0.06))
        XCTAssertEqual(CoveredBars.bottomBar(cover: .card, to: 0, seconds: 0), .returns(after: 0, in: 0), "Reduce Motion: in one step")
    }

    func testAQuestionTreatsBothBarsTheSame() {
        XCTAssertEqual(CoveredBars.bottomBar(cover: .question, to: 1, seconds: 0.2), .withTop)
        XCTAssertEqual(CoveredBars.bottomBar(cover: .question, to: 0, seconds: 0.18), .withTop)
    }

    func testTheButtonsAreAsVisibleAsTheDarkLets() {
        XCTAssertEqual(CoveredBars.shown(dark: 0), 1)
        XCTAssertEqual(CoveredBars.shown(dark: 0.25), 0.75)
        XCTAssertEqual(CoveredBars.shown(dark: 1.4), 0)
        XCTAssertEqual(CoveredBars.shown(dark: -1), 1)
    }
}
