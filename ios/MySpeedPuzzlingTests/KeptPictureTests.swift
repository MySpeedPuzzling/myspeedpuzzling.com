import HotwireNative
@testable import MySpeedPuzzling
import XCTest

/// A page further down a stack is shown on Back as the picture Hotwire kept of it. After another look was chosen that picture is of
/// the wrong one, so it goes (PageLook.wear)
@MainActor
final class KeptPictureTests: XCTestCase {
    func testThePictureGoesOnlyWhenTheLookOfItsScreenChanges() throws {
        try XCTSkipUnless(Environment.darkLookEnabled)
        let before = Appearance.shared.setting
        let screen = Screen(url: URL(string: "https://example.com/en/puzzle")!)
        defer { screen.pageLook.said(.said(before ?? .auto, staysLight: false)) }

        screen.pageLook.said(.said(.light, staysLight: false))
        let start = screen.pictures.cleared
        screen.pageLook.wear()
        XCTAssertEqual(screen.pictures.cleared, start, "same look: Back shows the picture, no blank page")

        // Chosen on another page
        let other = Screen(url: URL(string: "https://example.com/en/appearance")!)
        other.pageLook.said(.said(.dark, staysLight: false))
        XCTAssertEqual(screen.overrideUserInterfaceStyle, .dark)
        XCTAssertEqual(screen.pictures.cleared, start + 1)
    }

    private final class Screen: HotwireWebViewController, HasPageLook {
        let pictures = Pictures(frame: .zero)
        override var visitableView: VisitableView { pictures }
        private(set) lazy var pageLook = PageLook(self)
    }

    private final class Pictures: VisitableView {
        private(set) var cleared = 0
        override func clearScreenshot() {
            cleared += 1
            super.clearScreenshot()
        }
    }
}
