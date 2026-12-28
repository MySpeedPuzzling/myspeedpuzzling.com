import XCTest

/// A Bootstrap modal open in a page under the iOS 26 glass top bar (a guest's members-only modal from the locked
/// part of a puzzle page's Insights): the strip under the bar is dimmed like the rest of the page, never black (`_native-app.scss`
/// `.modal-backdrop`) - read from a screenshot's pixels. Against a running site (signed out):
/// `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/ModalUnderGlassBarWalkTests test`
final class ModalUnderGlassBarWalkTests: XCTestCase {
    func testMembersModalOnAPuzzlePage() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        let app = XCUIApplication()
        app.launch()
        // A puzzle page (pushed on Puzzles, under the glass bar): the locked part of its Insights opens the members-only modal
        XCTAssertTrue(app.tabBars.buttons["Puzzles"].waitForExistence(timeout: 60))
        sleep(3)
        app.tabBars.buttons["Puzzles"].tap()
        let puzzle = app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH %@", "Puzzle 1")).firstMatch
        XCTAssertTrue(puzzle.waitForExistence(timeout: 60))
        puzzle.tap()
        let insights = app.webViews.buttons["Insights"].firstMatch
        XCTAssertTrue(insights.waitForExistence(timeout: 60))
        sleep(2)
        insights.tap()
        let locked = app.webViews.buttons.matching(NSPredicate(format: "label CONTAINS %@", "What this puzzle is like")).firstMatch
        XCTAssertTrue(locked.waitForExistence(timeout: 60))
        sleep(2)
        locked.tap()
        // The modal and its backdrop are in (fade 0.15 s)
        sleep(3)
        let luminance = topStripLuminance(XCUIScreen.main.screenshot().image)
        XCTAssertGreaterThan(luminance, 40, "the area under the bar is dimmed, not black")
    }

    /// The mean luminance (0-255) of a patch under the glass bar, left of the centre (the Dynamic Island and the bar's
    /// buttons stay out): black = 0, the dimmed white page ≈ 128
    private func topStripLuminance(_ image: UIImage) -> Double {
        guard let cg = image.cgImage else { return 0 }
        let width = 20, height = 10
        var pixels = [UInt8](repeating: 0, count: width * height * 4)
        let context = CGContext(data: &pixels, width: width, height: height, bitsPerComponent: 8, bytesPerRow: width * 4,
                                space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        let x = CGFloat(cg.width) * 0.33, y = CGFloat(cg.height) * 0.075
        context?.draw(cg, in: CGRect(x: -x, y: -(CGFloat(cg.height) - y - CGFloat(height)), width: CGFloat(cg.width), height: CGFloat(cg.height)))
        var sum = 0.0
        for i in stride(from: 0, to: pixels.count, by: 4) {
            sum += 0.299 * Double(pixels[i]) + 0.587 * Double(pixels[i + 1]) + 0.114 * Double(pixels[i + 2])
        }
        return sum / Double(width * height)
    }
}
