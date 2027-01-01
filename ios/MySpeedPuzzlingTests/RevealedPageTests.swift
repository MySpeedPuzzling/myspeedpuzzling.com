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

    // MARK: - The screens under a page iOS ended (Navigator.recreateWebView gives the new session only the top one)

    func testOnlyAReplacedScreenWithoutAPageGetsTheLiveSession() {
        XCTAssertEqual(RevealedPage.reattachment(hold: .replaced, hasWebView: false, sessionHasPage: true), .hotwireLoads)
        XCTAssertEqual(RevealedPage.reattachment(hold: .replaced, hasWebView: false, sessionHasPage: false), .appLoads)
        for hasPage in [true, false] {
            XCTAssertNil(RevealedPage.reattachment(hold: .replaced, hasWebView: true, sessionHasPage: hasPage), "a page that is there may hold typed words")
            for hold in [RevealedPage.Hold.live, .liveWithoutPage, nil] {
                XCTAssertNil(RevealedPage.reattachment(hold: hold, hasWebView: false, sessionHasPage: hasPage), "Hotwire's own, a first page too")
            }
        }
    }

    /// Back from the page that was loaded again. Through Hotwire 1.3.1's own session
    func testHotwireLoadsAReattachedScreenAsForAnyBack() throws {
        let session = try newSession()
        let top = try screen("top")
        session.visit(top)
        session.visitableViewDidAppear(top)

        let below = try screen("below")
        XCTAssertEqual(RevealedPage.reattach(below, to: session, hold: .replaced), .hotwireLoads)
        XCTAssertTrue(session.activeVisitable === top, "nothing is loaded before Hotwire hears of it")
        session.visitableViewWillAppear(below)
        XCTAssertTrue(session.activeVisitable === below)
        XCTAssertTrue(below.visitableView.webView === session.webView)
        session.visitableViewDidAppear(below)
        XCTAssertTrue(session.topmostVisitable === below)
    }

    /// Me goes back to its menu while hidden: the page loaded again over it never appeared
    func testTheAppLoadsAScreenOfASessionWithoutAPage() throws {
        let session = try newSession()
        let top = try screen("top")
        session.visit(top)

        let below = try screen("below")
        below.visitableDelegate = session
        session.visitableViewWillAppear(below)
        session.visitableViewDidAppear(below)
        XCTAssertNil(below.visitableView.webView, "the live session alone is not enough: Hotwire starts no visit")

        below.visitableDelegate = nil
        XCTAssertEqual(RevealedPage.reattach(below, to: session, hold: .replaced), .appLoads)
        session.visitableViewWillAppear(below)
        session.visitableViewDidAppear(below)
        XCTAssertTrue(below.visitableView.webView === session.webView)
        XCTAssertTrue(session.topmostVisitable === below)
    }

    /// Hotwire tells its session nothing of a screen that appears with this reason
    func testAPopToTheFirstScreenLeavesTheReasonOfTheTab() throws {
        let session = try newSession()
        let menu = try screen("menu")
        let top = try screen("top")
        let stack = HotwireNavigationController()
        stack.setViewControllers([menu], animated: false)
        menu.appearReason = .tabSelected
        stack.pushViewController(top, animated: false)
        session.visit(top)
        session.visitableViewDidAppear(top)
        stack.popToRootViewController(animated: false)
        XCTAssertEqual(menu.appearReason, .tabSelected)

        XCTAssertNotNil(RevealedPage.reattach(menu, to: session, hold: .replaced))
        XCTAssertEqual(menu.appearReason, .revealedByPop)
    }

    /// What the page loaded anew says of its typed words reaches the screen, and what its old page said is over with it
    func testAReattachedScreenHearsItsPagesTypedWords() async throws {
        let form = try screen("form")
        let stack = HotwireNavigationController()
        stack.setViewControllers([try screen("first"), form], animated: false)
        let ended = try newSession()
        ended.visit(form)
        ended.visitableViewDidAppear(form)
        try await say(held: true, to: form)
        XCTAssertNotNil(form.navigationItem.backAction, "Back asks")
        ended.visit(try screen("top"))
        XCTAssertNil(form.visitableView.webView)

        let session = try newSession()
        let top = try screen("top")
        session.visit(top)
        session.visitableViewDidAppear(top)
        XCTAssertNotNil(RevealedPage.reattach(form, to: session, hold: .replaced))
        session.visitableViewWillAppear(form)
        session.visitableViewDidAppear(form)
        XCTAssertTrue(form.bridgeDelegate.webView === session.webView)

        try await say(held: false, to: form)
        XCTAssertNil(form.navigationItem.backAction, "the old page's words are gone: nothing asks")
        try await say(held: true, to: form)
        XCTAssertNotNil(form.navigationItem.backAction, "typed again: Back asks")
    }

    private func newSession() throws -> Session {
        Session(webView: try XCTUnwrap(Hotwire.config.makeWebView() as? MspWebView))
    }

    private func screen(_ name: String) throws -> MspWebViewController {
        MspWebViewController(url: try XCTUnwrap(URL(string: "about:blank?\(name)")))
    }

    /// As the page's native_leave_guard_controller.js does when it connects and when words are typed
    private func say(held: Bool, to screen: MspWebViewController) async throws {
        let url = screen.bridgeDelegate.webView?.url?.absoluteString ?? screen.bridgeDelegate.location
        let message = Message(id: "1", component: LeaveGuardComponent.name, event: "change", metadata: .init(url: url), jsonData: "{\"held\":\(held)}")
        XCTAssertTrue(screen.bridgeDelegate.bridgeDidReceiveMessage(message))
        // The component answers in a Task of its own
        for _ in 0..<50 where (screen.navigationItem.backAction != nil) != held {
            try await Task.sleep(nanoseconds: 20_000_000)
        }
    }

    private func verdict(hasWebView: Bool = false, inWindow: Bool = true, inFront: Bool = true, moving: Bool = false, showsError: Bool = false, loads: Int = 0) -> LostPage.Verdict {
        LostPage.verdict(hasWebView: hasWebView, inWindow: inWindow, inFront: inFront, moving: moving, showsError: showsError, loads: loads)
    }
}
