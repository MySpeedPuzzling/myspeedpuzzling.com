import HotwireNative
import WebKit
import XCTest
@testable import MySpeedPuzzling

/// A page iOS ended loads again when its screen appears (WebProcessWatch.swift EndedPage); walked by EndedTabsWalkTests.
@MainActor
final class EndedPageTests: XCTestCase {
    func testAnEndedPageLoadsWhenItsScreenAppears() {
        XCTAssertTrue(EndedPage.loads(hasEnded: true, showsError: false))
        XCTAssertFalse(EndedPage.loads(hasEnded: false, showsError: false), "a living page is left alone")
        XCTAssertFalse(EndedPage.loads(hasEnded: true, showsError: true), "the error screen has its own Try again")
    }

    func testTheWebViewKnowsItEndedUntilSomethingLoads() throws {
        let webView = try XCTUnwrap(Hotwire.config.makeWebView() as? MspWebView)
        let hotwire = TerminationDelegate()
        webView.navigationDelegate = hotwire
        XCTAssertFalse(webView.hasEnded)

        try end(webView)
        XCTAssertTrue(webView.hasEnded)
        XCTAssertEqual(hotwire.terminations, 1, "Hotwire hears it too")

        webView.load(URLRequest(url: try XCTUnwrap(URL(string: "about:blank"))))
        XCTAssertFalse(webView.hasEnded)

        try end(webView)
        webView.loadHTMLString("<p></p>", baseURL: nil)
        XCTAssertFalse(webView.hasEnded, "a cold visit with a form's response loads its HTML")
    }

    /// Pins the gap in Hotwire 1.3.1 that EndedPage closes: a page loaded in a screen that never appeared is not its
    /// session's topmost one, so `reload()` - Hotwire's answer to an ended process - does nothing. Fails once
    /// `reload()` closes it; a fix elsewhere in Hotwire (Navigator) goes unnoticed here, and does no harm.
    func testHotwireDoesNotReloadAPageThatNeverAppeared() throws {
        let webView = try XCTUnwrap(Hotwire.config.makeWebView() as? MspWebView)
        let session = Session(webView: webView)
        let screen = MspWebViewController(url: try XCTUnwrap(URL(string: "about:blank")))
        session.visit(screen)
        XCTAssertTrue(session.activeVisitable === screen)
        XCTAssertNil(session.topmostVisitable)

        webView.navigationDelegate = TerminationDelegate.shared
        try end(webView)
        session.reload()
        XCTAssertTrue(webView.hasEnded, "nothing was loaded")

        session.visit(screen, reload: true)
        XCTAssertFalse(webView.hasEnded, "what EndedPage does")
    }

    /// As WebKit tells it: through the delegate it holds, our proxy
    private func end(_ webView: MspWebView) throws {
        let proxy = try XCTUnwrap(webView.webKitsNavigationDelegate as? NavigationDelegateProxy)
        proxy.webViewWebContentProcessDidTerminate(webView)
    }
}

private final class TerminationDelegate: NSObject, WKNavigationDelegate {
    static let shared = TerminationDelegate()
    private(set) var terminations = 0

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        terminations += 1
    }
}
