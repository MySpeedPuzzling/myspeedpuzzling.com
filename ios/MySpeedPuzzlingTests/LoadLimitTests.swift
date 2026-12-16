import WebKit
import XCTest
@testable import MySpeedPuzzling

/// A page the server never answers fails soon (LoadLimit.swift); the walks: NoEndlessLoadingTests
final class LoadLimitTests: XCTestCase {
    func testAPageLoadWaitsNoLongerThanTheLimit() throws {
        let url = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com/en/hub"))
        XCTAssertEqual(LoadLimit.limited(URLRequest(url: url)).timeoutInterval, LoadLimit.silence)
        XCTAssertEqual(LoadLimit.limited(URLRequest(url: url)).url, url)
        // A shorter one of its own stays
        XCTAssertEqual(LoadLimit.limited(URLRequest(url: url, timeoutInterval: 5)).timeoutInterval, 5)
    }

    @MainActor
    func testTheAppsOwnClockCountsOnlyWhileTheAppIsOpen() {
        let clock = AnswerClock()
        var silent = 0
        func tick(_ times: Int, open: Bool = true) {
            for _ in 0..<times { clock.tick(open: open) }
        }
        tick(20)
        XCTAssertEqual(silent, 0, "not started")

        clock.start(limit: 16) { silent += 1 }
        tick(15)
        tick(100, open: false)
        XCTAssertEqual(silent, 0)
        clock.answeredWithARedirect()
        tick(15)
        XCTAssertEqual(silent, 0, "the next address gets the whole time")
        tick(1)
        XCTAssertEqual(silent, 1)
        XCTAssertFalse(clock.isRunning)
        tick(20)
        XCTAssertEqual(silent, 1, "once")

        clock.start(limit: 16) { silent += 1 }
        clock.stop()
        tick(20)
        XCTAssertEqual(silent, 1, "answered")
    }

    @MainActor
    func testALoadNobodyAnswersFailsOnce() throws {
        let (webView, visit) = try silentLoad(delegate: ColdBoot())
        XCTAssertTrue(webView.answerClock.isRunning)
        for _ in 0..<(LoadLimit.firstAnswer * 2) { webView.answerClock.tick(open: true) }
        XCTAssertEqual(visit.failures, [URLError.timedOut.rawValue])
        RunLoop.main.run(until: Date().addingTimeInterval(0.5))
        XCTAssertEqual(visit.failures.first, URLError.timedOut.rawValue)
    }

    @MainActor
    func testAnAnswerOrTheNextDelegateEndsTheClock() throws {
        let (webView, visit) = try silentLoad(delegate: ColdBoot())
        webView.navigationDelegate = nil
        XCTAssertFalse(webView.answerClock.isRunning)

        webView.navigationDelegate = visit
        webView.load(URLRequest(url: try XCTUnwrap(URL(string: "msp-test://answers"))))
        XCTAssertTrue(webView.answerClock.isRunning)
        wait(for: [visit.committed], timeout: 20)
        XCTAssertFalse(webView.answerClock.isRunning)
        XCTAssertEqual(visit.failures, [])
    }

    /// Hotwire's session between visits: nobody would take the failure
    @MainActor
    func testNoClockWhereNobodyTakesTheFailure() throws {
        XCTAssertFalse(try silentLoad(delegate: Session()).0.answerClock.isRunning)
    }

    @MainActor
    private func silentLoad<Delegate: WKNavigationDelegate>(delegate: Delegate) throws -> (MspWebView, Delegate) {
        let configuration = WKWebViewConfiguration()
        configuration.setURLSchemeHandler(Server(), forURLScheme: "msp-test")
        let webView = MspWebView(frame: .zero, configuration: configuration)
        webView.navigationDelegate = delegate
        webView.load(URLRequest(url: try XCTUnwrap(URL(string: "msp-test://silent"))))
        return (webView, delegate)
    }

    private final class ColdBoot: NSObject, WKNavigationDelegate {
        var failures: [Int] = []
        let committed = XCTestExpectation(description: "committed")

        func webView(_ webView: WKWebView, didCommit navigation: WKNavigation!) { committed.fulfill() }

        func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
            failures.append((error as NSError).code)
        }
    }

    private final class Session: NSObject, WKNavigationDelegate {}

    private final class Server: NSObject, WKURLSchemeHandler {
        func webView(_ webView: WKWebView, start task: WKURLSchemeTask) {
            guard let url = task.request.url, url.host == "answers" else { return }
            task.didReceive(URLResponse(url: url, mimeType: "text/html", expectedContentLength: 2, textEncodingName: "utf-8"))
            task.didReceive(Data("ok".utf8))
            task.didFinish()
        }

        func webView(_ webView: WKWebView, stop task: WKURLSchemeTask) {}
    }
}
