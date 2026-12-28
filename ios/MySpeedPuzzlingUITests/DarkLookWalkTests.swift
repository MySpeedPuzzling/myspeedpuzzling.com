import XCTest

/// The dark look on a phone that is dark (docs/features/mobile-apps/dark-mode.md): a walk with pictures, by hand only
/// (`MSP_DARK_LOOK_WALK=1`, a build with `MSP_DARK_LOOK = YES`, a server with `DARK_MODE=everybody`). The assertions look for
/// light where nothing light may be: a frame with a light middle is a flash.
final class DarkLookWalkTests: XCTestCase {
    private let app = XCUIApplication()
    private let environment = ProcessInfo.processInfo.environment

    override func setUpWithError() throws {
        try XCTSkipUnless(environment["MSP_DARK_LOOK_WALK"] == "1", "A walk by hand: MSP_DARK_LOOK_WALK=1")
        continueAfterFailure = true
        XCUIDevice.shared.appearance = .dark
        app.launch()
        shot("dark-0-launch")
        XCTAssertTrue(app.tabBars.firstMatch.waitForExistence(timeout: 60))
        try startFromAutomatic()
    }

    /// A walk that broke off leaves its choice on the phone: every test starts from Automatic, launched anew
    private func startFromAutomatic() throws {
        sleep(6)
        guard lightness(shot("dark-0-start")) > 0.5 else { return }
        openAppearance()
        choose("Automatic")
        app.terminate()
        app.launch()
        sleep(6)
        try XCTSkipIf(lightness(shot("dark-0-start-again")) > 0.5, "Light on Automatic: the site or the build has no dark look")
    }

    override func tearDown() {
        XCUIDevice.shared.appearance = .light
    }

    func testNoTabComesUpLight() {
        // The hidden tabs have loaded by now, in no window: they answered "light" until they are shown
        sleep(8)
        shot("dark-1-home")
        for tab in ["Puzzles", "Community", "Me", "Add", "Home"] {
            app.tabBars.buttons[tab].firstMatch.tap()
            for moment in 0..<4 {
                let light = lightness(shot("dark-2-\(tab)-\(moment)"))
                XCTAssertLessThan(light, 0.5, "\(tab), picture \(moment)")
            }
            sleep(3)
            XCTAssertLessThan(lightness(shot("dark-3-\(tab)")), 0.5, "\(tab), settled")
        }
    }

    func testASheetAndTheMenuAreDark() {
        sleep(6)
        app.navigationBars.buttons["Sign in"].firstMatch.tap()
        for moment in 0..<3 { XCTAssertLessThan(lightness(shot("dark-4-sheet-\(moment)")), 0.5, "sheet, picture \(moment)") }
        sleep(3)
        XCTAssertLessThan(lightness(shot("dark-4-sheet")), 0.5, "sheet, settled")
        app.navigationBars.buttons.matching(NSPredicate(format: "label IN %@", ["Close", "close"])).firstMatch.tap()
        sleep(2)
        let menu = app.navigationBars.buttons["Open navigation menu"].firstMatch
        guard menu.waitForExistence(timeout: 5) else { return }
        menu.tap()
        sleep(1)
        shot("dark-5-menu")
    }

    /// The phone turns light and dark again under the open app: the page and the bars follow
    func testThePhoneChangesWhileTheAppIsOpen() {
        sleep(6)
        app.tabBars.buttons["Puzzles"].firstMatch.tap()
        sleep(3)
        XCUIDevice.shared.appearance = .light
        sleep(2)
        XCTAssertGreaterThan(lightness(shot("dark-6-now-light")), 0.5)
        XCUIDevice.shared.appearance = .dark
        sleep(2)
        XCTAssertLessThan(lightness(shot("dark-7-dark-again")), 0.5)
        // A tab that was hidden meanwhile
        app.tabBars.buttons["Community"].firstMatch.tap()
        XCTAssertLessThan(lightness(shot("dark-8-hidden-tab")), 0.5)
    }

    /// Light chosen on a dark phone holds everywhere: on the page itself, in a tab that was hidden, after the app starts again
    func testTheChoiceHoldsEverywhere() {
        sleep(6)
        openAppearance()
        shot("dark-9-choose")
        choose("Light")
        XCTAssertGreaterThan(lightness(shot("dark-10-light-chosen")), 0.5)
        // Back to the page below, which was drawn before the choice, and the word on the menu's line
        app.navigationBars.buttons.firstMatch.tap()
        for moment in 0..<4 { XCTAssertGreaterThan(lightness(shot("dark-10-back-\(moment)")), 0.5, "Back, picture \(moment)") }
        // The word is a text of its own beside the line's name on iOS 27, on iOS 26 it can be read a moment later
        openMenu("dark-10-menu")
        func word(_ word: String) -> XCUIElement {
            app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label ENDSWITH %@", word)).firstMatch
        }
        XCTAssertTrue(word("Light").waitForExistence(timeout: 5), "the menu's line says the new choice: \(app.webViews.firstMatch.debugDescription)")
        XCTAssertFalse(word("Automatic").exists, "and not the old one")
        app.terminate()
        app.launch()
        sleep(6)
        app.tabBars.buttons["Community"].firstMatch.tap()
        for moment in 0..<4 { XCTAssertGreaterThan(lightness(shot("dark-11-other-tab-\(moment)")), 0.5, "another tab, picture \(moment)") }
        app.terminate()
        app.launch()
        for moment in 0..<4 { XCTAssertGreaterThan(lightness(shot("dark-12-again-\(moment)")), 0.5, "started again, picture \(moment)") }
        sleep(6)
        openAppearance()
        choose("Automatic")
        XCTAssertLessThan(lightness(shot("dark-13-automatic")), 0.5)
    }

    /// A page above another, Back, and the search: each waits on the dark ground
    func testADeeperPageAndTheSearchAreDark() {
        app.tabBars.buttons["Puzzles"].firstMatch.tap()
        sleep(3)
        let puzzle = app.webViews.links.matching(NSPredicate(format: "label CONTAINS %@", "Puzzle 1")).firstMatch
        XCTAssertTrue(puzzle.waitForExistence(timeout: 20))
        puzzle.tap()
        for moment in 0..<6 { XCTAssertLessThan(lightness(shot("dark-14-deeper-\(moment)")), 0.5, "a deeper page, picture \(moment)") }
        app.navigationBars.buttons.firstMatch.tap()
        for moment in 0..<4 { XCTAssertLessThan(lightness(shot("dark-15-back-\(moment)")), 0.5, "Back, picture \(moment)") }
        app.navigationBars.buttons["Search"].firstMatch.tap()
        for moment in 0..<6 { XCTAssertLessThan(lightness(shot("dark-16-search-\(moment)")), 0.5, "search, picture \(moment)") }
    }

    private func openAppearance() {
        openMenu("dark-9-menu").tap()
        sleep(5)
    }

    /// Opens the menu, scrolled to its line "Appearance"
    @discardableResult
    private func openMenu(_ name: String) -> XCUIElement {
        app.navigationBars.buttons["Open navigation menu"].firstMatch.tap()
        let line = app.webViews.links.matching(NSPredicate(format: "label BEGINSWITH %@", "Appearance")).firstMatch
        XCTAssertTrue(line.waitForExistence(timeout: 20))
        for _ in 0..<6 where !line.isHittable { app.swipeUp() }
        sleep(1)
        shot(name)
        return line
    }

    /// A choice is a radio button or a button, whichever the page has
    private func choose(_ name: String) {
        let choice = app.webViews.descendants(matching: .any).matching(NSPredicate(format: "label BEGINSWITH %@", name)).firstMatch
        XCTAssertTrue(choice.waitForExistence(timeout: 20), name)
        choice.tap()
        sleep(2)
    }

    // MARK: -

    /// The middle of the screen's left edge, where every page shows its ground: 0 black, 1 white
    private func lightness(_ screenshot: XCUIScreenshot) -> CGFloat {
        guard let image = screenshot.image.cgImage,
              let strip = image.cropping(to: CGRect(x: 2, y: Int(Double(image.height) * 0.45), width: 6, height: image.height / 10)) else { return 1 }
        var pixel = [UInt8](repeating: 0, count: 4)
        let context = CGContext(data: &pixel, width: 1, height: 1, bitsPerComponent: 8, bytesPerRow: 4, space: CGColorSpaceCreateDeviceRGB(), bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)
        context?.interpolationQuality = .medium
        context?.draw(strip, in: CGRect(x: 0, y: 0, width: 1, height: 1))
        return (CGFloat(pixel[0]) + CGFloat(pixel[1]) + CGFloat(pixel[2])) / 765
    }

    @discardableResult
    private func shot(_ name: String) -> XCUIScreenshot {
        let screenshot = app.screenshot()
        let attachment = XCTAttachment(screenshot: screenshot)
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
        if let directory = environment["MSP_WALK_SCREENSHOTS"] {
            try? screenshot.pngRepresentation.write(to: URL(fileURLWithPath: directory).appendingPathComponent("\(name).png"))
        }
        return screenshot
    }
}
