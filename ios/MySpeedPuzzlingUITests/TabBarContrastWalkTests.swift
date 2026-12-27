import XCTest

/// The line around the selected tab (TabBarContrast.swift) is there after launch and goes with the selection - read from
/// screenshots, in the soft look or, with Increase Contrast or Reduce Transparency on, in the strong one. Against a running site, signed out:
/// `TEST_RUNNER_MSP_SITE_TESTS=1 xcodebuild … -only-testing:MySpeedPuzzlingUITests/TabBarContrastWalkTests test`
final class TabBarContrastWalkTests: XCTestCase {
    func testTheLineFollowsTheSelectedTab() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        let app = XCUIApplication()
        app.launch()
        let buttons = app.tabBars.buttons
        XCTAssertTrue(buttons["Home"].waitForExistence(timeout: 60))
        sleep(6)
        for name in ["Home", "Puzzles", "Community", "Add", "Me", "Home"] {
            buttons[name].tap()
            sleep(3)
            let shot = XCUIScreen.main.screenshot()
            let attachment = XCTAttachment(screenshot: shot)
            attachment.name = "tab-\(name)"
            attachment.lifetime = .keepAlways
            add(attachment)
            XCTAssertTrue(isLight(buttons[name].frame, in: shot.image, width: app.frame.width), "\(name)'s marker is light")
            for other in ["Home", "Puzzles", "Add", "Community", "Me"] {
                XCTAssertEqual(hasLine(buttons[other].frame, in: shot.image, width: app.frame.width), other == name, "\(other) at \(buttons[other].frame) while \(name) is selected")
            }
        }
    }

    /// A finger sliding along the bar takes the marker with it: the line ends on the tab under the finger
    func testTheLineFollowsADrag() throws {
        try XCTSkipUnless(ProcessInfo.processInfo.environment["MSP_SITE_TESTS"] == "1", "Needs the site (MSP_SITE_TESTS=1)")
        let app = XCUIApplication()
        app.launch()
        let buttons = app.tabBars.buttons
        XCTAssertTrue(buttons["Home"].waitForExistence(timeout: 60))
        sleep(6)
        buttons["Home"].press(forDuration: 0.4, thenDragTo: buttons["Community"], withVelocity: .slow, thenHoldForDuration: 0.3)
        sleep(3)
        XCTAssertTrue(buttons["Community"].isSelected)
        XCTAssertTrue(hasLine(buttons["Community"].frame, in: XCUIScreen.main.screenshot().image, width: app.frame.width))
        XCTAssertFalse(hasLine(buttons["Home"].frame, in: XCUIScreen.main.screenshot().image, width: app.frame.width))
    }

    /// The line's coral (soft #F2A19E, strong #C22B2F) on the top edge of the tab, left of its middle, where no icon reaches
    private func hasLine(_ frame: CGRect, in image: UIImage, width: CGFloat) -> Bool {
        let corals = [[0xF2, 0xA1, 0x9E], [0xC2, 0x2B, 0x2F]]
        return pixels(CGRect(x: frame.midX - 18, y: frame.minY - 2, width: 1, height: 8), in: image, screenWidth: width).contains { pixel in
            corals.contains { coral in zip(pixel, coral).allSatisfy { abs($0 - $1) < 24 } }
        }
    }

    /// The marker inside the line, left of the icon: light also over dark content, so the label is readable
    private func isLight(_ frame: CGRect, in image: UIImage, width: CGFloat) -> Bool {
        pixels(CGRect(x: frame.minX + 8, y: frame.midY - 2, width: 4, height: 4), in: image, screenWidth: width).allSatisfy { pixel in
            pixel.allSatisfy { $0 > 180 }
        }
    }

    private func pixels(_ rect: CGRect, in image: UIImage, screenWidth: CGFloat) -> [[Int]] {
        guard let cg = image.cgImage else { return [] }
        let scale = CGFloat(cg.width) / screenWidth
        let width = Int(rect.width * scale), height = Int(rect.height * scale)
        var bytes = [UInt8](repeating: 0, count: width * height * 4)
        let context = CGContext(data: &bytes, width: width, height: height, bitsPerComponent: 8, bytesPerRow: width * 4,
                                space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        let y = CGFloat(cg.height) - rect.minY * scale - CGFloat(height)
        context?.draw(cg, in: CGRect(x: -rect.minX * scale, y: -y, width: CGFloat(cg.width), height: CGFloat(cg.height)))
        return stride(from: 0, to: bytes.count, by: 4).map { start in (0..<3).map { Int(bytes[start + $0]) } }
    }
}
