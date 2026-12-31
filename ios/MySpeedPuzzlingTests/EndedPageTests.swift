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

        webView.load(URLRequest(url: try XCTUnwrap(URL(string: "about:blank"))))
        XCTAssertFalse(webView.hasEnded)

        try end(webView)
        webView.loadHTMLString("<p></p>", baseURL: nil)
        XCTAssertFalse(webView.hasEnded, "a cold visit with a form's response loads its HTML")
    }

    func testHotwireHearsOnlyWhatItShallLoadAgain() {
        let hotwire = TerminationDelegate()
        NavigationDelegateProxy(target: hotwire, onTerminate: { _ in false }).webViewWebContentProcessDidTerminate(WKWebView())
        XCTAssertEqual(hotwire.terminations, 0)
        NavigationDelegateProxy(target: hotwire, onTerminate: { _ in true }).webViewWebContentProcessDidTerminate(WKWebView())
        XCTAssertEqual(hotwire.terminations, 1)
    }

    func testWhoBringsAnEndedPageBack() {
        func recovery(inBackground: Bool = false, inWindow: Bool = true, inFront: Bool = true, again: Bool = false) -> EndedPage.Recovery {
            EndedPage.recovery(inBackground: inBackground, inWindow: inWindow, inFront: inFront, endsAgainAndAgain: again)
        }
        XCTAssertEqual(recovery(), .hotwire, "the page in front comes back at once")
        XCTAssertEqual(recovery(again: true), .errorScreen)
        XCTAssertEqual(recovery(inWindow: false, inFront: false), .whenShown, "a hidden tab waits until it is opened")
        XCTAssertEqual(recovery(inFront: false), .hotwire, "under a sheet nothing tells when it is shown again")
        XCTAssertEqual(recovery(inBackground: true, inWindow: false, inFront: false), .hotwire, "in the background: Hotwire's, on the return")
    }

    func testThePageInFrontEndingTwiceWithinHalfAMinuteIsALoop() {
        let start = Date(timeIntervalSince1970: 1_000_000)
        var loop = EndedPageLoop()
        XCTAssertFalse(loop.ended(path: "/en/puzzled/2026", now: start), "the first time it loads again by itself")
        XCTAssertTrue(loop.ended(path: "/en/puzzled/2026", now: start.addingTimeInterval(3)))

        loop.startAgain()
        XCTAssertFalse(loop.ended(path: "/en/puzzled/2026", now: start.addingTimeInterval(10)), "after the error screen: once by itself again")
        XCTAssertFalse(loop.ended(path: "/en/hub", now: start.addingTimeInterval(12)), "another page")
        XCTAssertFalse(loop.ended(path: "/en/hub", now: start.addingTimeInterval(50)), "long after")
    }

    func testThePageThatKeepsEndingHasItsOwnWords() {
        XCTAssertEqual(ErrorKind(.pageKeepsEnding), .ended)
        XCTAssertTrue(ErrorKind.ended.canRetry)
        XCTAssertFalse(ConnectionReturn.retries(.ended), "never by itself")
        XCTAssertNotEqual(ErrorKind.ended.title, "error.ended.title")
        XCTAssertNotEqual(ErrorKind.ended.message, "error.ended.message")
        XCTAssertTrue(ErrorKind.ended.message.contains(UIDevice.current.model), "an iPad is not called an iPhone")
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

    /// Sentry IOS-N: on the return to the app Hotwire reloads an ended page and then replaces its session all the same
    /// (`Navigator.recreateWebView`). The old web view still loads, WebKit remembers which methods its delegate had and
    /// asks the proxy of a delegate that is gone. Through WebKit itself: Swift's `delegate.webView?(…)` asks
    /// `responds(to:)` first and never shows it.
    func testALoadWhoseSessionIsGoneStopsInsteadOfCrashing() async throws {
        let webView = try XCTUnwrap(Hotwire.config.makeWebView() as? MspWebView)
        weak var gone: Session?
        try autoreleasepool {
            let session = Session(webView: webView)
            gone = session
            session.visit(MspWebViewController(url: try XCTUnwrap(URL(string: "data:text/html,old"))))
            XCTAssertNotNil(webView.navigationDelegate, "the visit loads")
        }
        XCTAssertNil(gone)
        XCTAssertNil(webView.navigationDelegate, "its visit is gone with it")
        XCTAssertNotNil(webView.webKitsNavigationDelegate, "WebKit still has the proxy")

        for _ in 0..<100 where webView.isLoading {
            try await Task.sleep(nanoseconds: 100_000_000)
        }
        XCTAssertFalse(webView.isLoading)
        XCTAssertNil(webView.backForwardList.currentItem, "nobody waits for this page: it is not loaded")
    }

    /// Whatever a delegate of Hotwire's answers, somebody answers once it is gone - fails when a new Hotwire has one more
    func testEveryCallOfAGoneDelegateHasAnAnswer() throws {
        let webView = try XCTUnwrap(Hotwire.config.makeWebView() as? MspWebView)
        let session = Session(webView: webView)
        session.visit(MspWebViewController(url: try XCTUnwrap(URL(string: "about:blank"))))
        let visit = try XCTUnwrap(webView.navigationDelegate)
        XCTAssertFalse(visit === session, "a cold boot has its own delegate")

        let calls = Self.navigationDelegateCalls()
        XCTAssertTrue(calls.contains(#selector(WKNavigationDelegate.webViewWebContentProcessDidTerminate(_:))))
        let proxy = try XCTUnwrap(Self.proxyOfAGoneDelegate())
        XCTAssertNil(proxy.target)
        for call in calls where session.responds(to: call) || visit.responds(to: call) {
            let answers = NavigationDelegateProxy.instancesRespond(to: call)
                || (proxy.forwardingTarget(for: call) as? NSObject)?.responds(to: call) == true
            XCTAssertTrue(answers, "\(call)")
        }
    }

    private static func proxyOfAGoneDelegate() -> NavigationDelegateProxy? {
        autoreleasepool { NavigationDelegateProxy(target: TerminationDelegate(), onTerminate: { _ in true }) }
    }

    private static func navigationDelegateCalls() -> [Selector] {
        var count: UInt32 = 0
        guard let calls = protocol_copyMethodDescriptionList(WKNavigationDelegate.self, false, true, &count) else { return [] }
        defer { free(calls) }
        return (0..<Int(count)).compactMap { calls[$0].name }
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
