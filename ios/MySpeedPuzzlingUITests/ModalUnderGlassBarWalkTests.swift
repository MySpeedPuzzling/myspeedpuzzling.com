import XCTest

/// A Bootstrap modal open in a page under the iOS 26 glass top bar (a guest's members-only modal from a puzzle page's
/// locked filters of the times): the strip under the bar is dimmed like the rest of the page, never black (`_native-app.scss`
/// `.modal-backdrop`), and the strip behind the glass menu goes on in the window's white (`_window.scss` `.bottom-edge`) -
/// read from a screenshot's pixels. Against a running site (signed out):
/// `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/ModalUnderGlassBarWalkTests test`
final class ModalUnderGlassBarWalkTests: XCTestCase {
    func testMembersModalOnAPuzzlePage() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        let app = XCUIApplication()
        app.launch()
        // A puzzle page (pushed on Puzzles, under the glass bar): the locked filters of its times open the members-only modal
        XCTAssertTrue(app.tabBars.buttons["Puzzles"].waitForExistence(timeout: 60))
        sleep(3)
        app.tabBars.buttons["Puzzles"].tap()
        let puzzle = app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH %@", "Puzzle 1")).firstMatch
        XCTAssertTrue(puzzle.waitForExistence(timeout: 60))
        puzzle.tap()
        let locked = app.webViews.buttons.matching(NSPredicate(format: "label CONTAINS %@", "Filters")).firstMatch
        XCTAssertTrue(locked.waitForExistence(timeout: 60))
        sleep(2)
        locked.tap()
        // The modal and its backdrop are in (fade 0.15 s)
        sleep(3)
        let screen = XCUIScreen.main.screenshot().image
        // Left of the centre: the Dynamic Island and the bar's buttons stay out. Black = 0, the dimmed white page ≈ 128
        XCTAssertGreaterThan(luminance(screen, x: 0.33, y: 0.075), 40, "the area under the bar is dimmed, not black")
        // At the edge, left of the menu
        XCTAssertGreaterThan(luminance(screen, x: 0.005, y: 0.96), 235, "the window goes on behind the menu, not the dimmed page")
    }

    /// The mean luminance (0-255) of a small patch that starts at this part of the screen's width and height
    private func luminance(_ image: UIImage, x left: CGFloat, y top: CGFloat) -> Double {
        guard let cg = image.cgImage else { return 0 }
        let width = 20, height = 10
        var pixels = [UInt8](repeating: 0, count: width * height * 4)
        let context = CGContext(data: &pixels, width: width, height: height, bitsPerComponent: 8, bytesPerRow: width * 4,
                                space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        let x = CGFloat(cg.width) * left, y = CGFloat(cg.height) * top
        context?.draw(cg, in: CGRect(x: -x, y: -(CGFloat(cg.height) - y - CGFloat(height)), width: CGFloat(cg.width), height: CGFloat(cg.height)))
        var sum = 0.0
        for i in stride(from: 0, to: pixels.count, by: 4) {
            sum += 0.299 * Double(pixels[i]) + 0.587 * Double(pixels[i + 1]) + 0.114 * Double(pixels[i + 2])
        }
        return sum / Double(width * height)
    }
}
