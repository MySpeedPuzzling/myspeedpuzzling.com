import HotwireNative
import WebKit
import XCTest
@testable import MySpeedPuzzling

/// Review R3-8 (bridge messages only from the page itself) and R1-13 (destructive confirmations).
@MainActor
final class FrameGuardTests: XCTestCase {
    private let production = URL(string: "https://myspeedpuzzling.com")!
    private let local = URL(string: "http://localhost:8080")!

    func testOnlyTheMainFrameOfTheOwnSiteIsTrusted() {
        XCTAssertTrue(FrameGuardedUserContentController.isTrusted(isMainFrame: true, scheme: "https", host: "myspeedpuzzling.com", port: 0, baseURL: production))
        XCTAssertTrue(FrameGuardedUserContentController.isTrusted(isMainFrame: true, scheme: "https", host: "MySpeedPuzzling.com", port: 443, baseURL: production))
        XCTAssertTrue(FrameGuardedUserContentController.isTrusted(isMainFrame: true, scheme: "http", host: "localhost", port: 8080, baseURL: local))

        XCTAssertFalse(FrameGuardedUserContentController.isTrusted(isMainFrame: false, scheme: "https", host: "myspeedpuzzling.com", port: 0, baseURL: production), "an iframe, even our own")
        XCTAssertFalse(FrameGuardedUserContentController.isTrusted(isMainFrame: true, scheme: "https", host: "www.youtube.com", port: 0, baseURL: production))
        XCTAssertFalse(FrameGuardedUserContentController.isTrusted(isMainFrame: true, scheme: "http", host: "myspeedpuzzling.com", port: 0, baseURL: production))
        XCTAssertFalse(FrameGuardedUserContentController.isTrusted(isMainFrame: true, scheme: "https", host: "evil-myspeedpuzzling.com", port: 0, baseURL: production))
        XCTAssertFalse(FrameGuardedUserContentController.isTrusted(isMainFrame: true, scheme: "http", host: "localhost", port: 8085, baseURL: local))
    }

    /// Pins the wiring to Hotwire 1.3.1: its web views come from our block, and Hotwire's Bridge adds the `bridge`
    /// handler through our content controller (else a Hotwire update moved it - look again)
    func testHotwiresBridgeHandlerGoesThroughTheGuard() {
        let webView = Hotwire.config.makeWebView()
        let controller = webView.configuration.userContentController as? FrameGuardedUserContentController
        XCTAssertNotNil(controller)
        XCTAssertEqual(controller?.guardedNames, ["bridge", ConfirmHints.handlerName])
    }

    func testADestructiveHintForTheSameQuestionTurnsTheButtonRed() {
        let now = Date()
        let hint = ConfirmHints.Hint(message: "Delete this time?", destructive: true, button: "Delete", at: now)
        XCTAssertEqual(ConfirmHints.resolve(message: "Delete this time?", hint: hint, now: now.addingTimeInterval(0.2), defaultButton: "OK"), .init(button: "Delete", destructive: true))
    }

    func testWithoutAMatchingFreshHintTheAlertStaysOk() {
        let now = Date()
        let hint = ConfirmHints.Hint(message: "Delete this time?", destructive: true, button: "Delete", at: now)
        XCTAssertEqual(ConfirmHints.resolve(message: "Leave the page?", hint: hint, now: now, defaultButton: "OK"), .init(button: "OK", destructive: false))
        XCTAssertEqual(ConfirmHints.resolve(message: "Delete this time?", hint: hint, now: now.addingTimeInterval(10), defaultButton: "OK"), .init(button: "OK", destructive: false))
        XCTAssertEqual(ConfirmHints.resolve(message: "Delete this time?", hint: nil, now: now, defaultButton: "OK"), .init(button: "OK", destructive: false))
        // Destructive without a verb: the red OK
        let noVerb = ConfirmHints.Hint(message: "Sure?", destructive: true, button: "  ", at: now)
        XCTAssertEqual(ConfirmHints.resolve(message: "Sure?", hint: noVerb, now: now, defaultButton: "OK"), .init(button: "OK", destructive: true))
    }
}
