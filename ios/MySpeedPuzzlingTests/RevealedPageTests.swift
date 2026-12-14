import HotwireNative
import WebKit
import XCTest
@testable import MySpeedPuzzling

/// The page Back reveals (RevealedPage.swift); walked by BackAfterDeployTests (UI tests).
@MainActor
final class RevealedPageTests: XCTestCase {
    func testDuringBackTheRevealedPageLoads() {
        XCTAssertEqual(RevealedPage.move(message: "pageInvalidated", settled: false), .loadRevealed)
        XCTAssertEqual(RevealedPage.move(message: "visitRequestFailedWithNonHttpStatusCode", settled: false), .holdUntilSettled)
    }

    func testEverythingElseIsHotwires() {
        // Outside a transition Hotwire reloads the right page itself
        XCTAssertEqual(RevealedPage.move(message: "pageInvalidated", settled: true), .pass)
        XCTAssertEqual(RevealedPage.move(message: "visitRequestFailedWithNonHttpStatusCode", settled: true), .pass)
        for message in ["visitRendered", "visitCompleted", "pageLoaded", nil] {
            XCTAssertEqual(RevealedPage.move(message: message, settled: false), .pass)
        }
    }

    /// Pins the wiring to Hotwire 1.3.1: its Session adds the `turbo` handler through our content controller, and its
    /// script posts these two messages (else a Hotwire update changed them - look again, #270 may be in)
    func testHotwiresTurboMessagesPassHere() throws {
        let webView = Hotwire.config.makeWebView()
        let session = Session(webView: webView)
        withExtendedLifetime(session) {
            let controller = webView.configuration.userContentController as? FrameGuardedUserContentController
            XCTAssertEqual(controller?.wrapsTurbo, true)
            let source = webView.configuration.userContentController.userScripts.map(\.source).joined()
            XCTAssertTrue(source.contains("postMessage(\"\(RevealedPage.invalidated)\""))
            XCTAssertTrue(source.contains("postMessage(\"\(RevealedPage.unreachable)\""))
        }
    }

    func testAScreenInFrontWithoutTheWebViewLoadsItsPage() {
        XCTAssertEqual(verdict(), .load)
        XCTAssertEqual(verdict(hasWebView: true), .fine)
        XCTAssertEqual(verdict(showsError: true), .fine, "the error screen has its own Try again")
    }

    func testItWaitsWhileTheScreenIsNotThePlayersYet() {
        XCTAssertEqual(verdict(moving: true), .wait, "a push, pop or swipe")
        XCTAssertEqual(verdict(inFront: false), .wait, "under a sheet")
        XCTAssertEqual(verdict(inWindow: false), .fine, "gone, or another tab: asked again when it appears")
    }

    func testItGivesUpInsteadOfLoadingForever() {
        XCTAssertEqual(verdict(loads: LostPage.maxLoads - 1), .load)
        XCTAssertEqual(verdict(loads: LostPage.maxLoads), .fine)
    }

    private func verdict(hasWebView: Bool = false, inWindow: Bool = true, inFront: Bool = true, moving: Bool = false, showsError: Bool = false, loads: Int = 0) -> LostPage.Verdict {
        LostPage.verdict(hasWebView: hasWebView, inWindow: inWindow, inFront: inFront, moving: moving, showsError: showsError, loads: loads)
    }
}
