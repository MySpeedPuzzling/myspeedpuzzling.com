import UIKit
import XCTest
@testable import MySpeedPuzzling

/// PageTextSize: the page text follows Dynamic Type like Android's WebView follows the font scale
/// (docs/features/mobile-apps/rc-fixes.md).
final class PageTextSizeTests: XCTestCase {
    func testTheDefaultSizeLeavesThePageAlone() {
        XCTAssertEqual(PageTextSize.percent(for: .large), 100)
        XCTAssertFalse(PageTextSize.script(percent: 100).contains("text-size-adjust"))
    }

    func testLargerSizesEnlargeThePageText() {
        XCTAssertGreaterThan(PageTextSize.percent(for: .extraExtraExtraLarge), 120)
        XCTAssertLessThan(PageTextSize.percent(for: .small), 100)
        XCTAssertTrue(PageTextSize.script(percent: 135).contains("-webkit-text-size-adjust: 135% !important"))
    }

    func testAccessibilitySizesStopAtAndroidsLargestScale() {
        XCTAssertEqual(PageTextSize.percent(for: .accessibilityExtraExtraExtraLarge), PageTextSize.maxPercent)
        XCTAssertEqual(PageTextSize.maxPercent, 200)
        XCTAssertGreaterThanOrEqual(PageTextSize.percent(for: .extraSmall), PageTextSize.minPercent)
    }
}
