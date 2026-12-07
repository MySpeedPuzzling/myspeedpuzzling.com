import UIKit
import XCTest
@testable import MySpeedPuzzling

/// "No connection" tries again by itself once the phone is online (ConnectionReturn.swift; docs/features/mobile-apps/
/// native-chrome.md "Back online") - the same table as Android's ConnectionReturnTest.
final class ConnectionReturnTests: XCTestCase {
    func testOnlyFailuresAConnectionCanFixTryAgainByThemselves() {
        XCTAssertTrue(ConnectionReturn.retries(.offline))
        XCTAssertTrue(ConnectionReturn.retries(.timeout))
        // A missing or refused page, a server error, anything else: the player decides
        for kind: ErrorKind in [.notFound, .forbidden, .server, .generic] {
            XCTAssertFalse(ConnectionReturn.retries(kind), kind.rawValue)
        }
        XCTAssertFalse(ConnectionReturn.retries(nil))
    }

    func testAPageTriesAgainOnlyOnItsErrorScreenOnlineAndOnceAtATime() {
        XCTAssertTrue(ConnectionReturn.shouldRetry(showsError: true, kind: .offline, retrying: false, online: true))
        // A page on screen, a try already running, still offline, a kind it never retries
        XCTAssertFalse(ConnectionReturn.shouldRetry(showsError: false, kind: .offline, retrying: false, online: true))
        XCTAssertFalse(ConnectionReturn.shouldRetry(showsError: true, kind: .offline, retrying: true, online: true))
        XCTAssertFalse(ConnectionReturn.shouldRetry(showsError: true, kind: .offline, retrying: false, online: false))
        XCTAssertFalse(ConnectionReturn.shouldRetry(showsError: true, kind: .server, retrying: false, online: true))
    }

    func testTheConnectionComesBackOnlyAfterItWasGone() {
        var state = ConnectionReturn.State()
        // Unknown counts as online; the first report is the starting point - the foreground has its own occasion
        XCTAssertTrue(state.isOnline)
        XCTAssertFalse(state.report(true))
        XCTAssertFalse(state.report(true))
        XCTAssertFalse(state.report(false))
        XCTAssertFalse(state.isOnline)
        XCTAssertTrue(state.report(true))
        // The path reported again while online: no second try
        XCTAssertFalse(state.report(true))
    }

    func testOfflineAtTheStartThenOnlineIsAReturn() {
        var state = ConnectionReturn.State()
        XCTAssertFalse(state.report(false))
        XCTAssertTrue(state.report(true))
    }

    @MainActor
    func testAFailedPageIsTriedOnceUntilItFailsAgainOrRenders() {
        let pages = FailedPages()
        let page = UIViewController()
        var tries = 0

        // No error screen on the page: nothing to try
        pages.failed(page, kind: .offline) { tries += 1 }
        XCTAssertFalse(pages.retry(page, online: true))
        XCTAssertEqual(tries, 0)

        // Rendered meanwhile: forgotten
        pages.rendered(page)
        XCTAssertFalse(pages.retry(page, online: true))
        XCTAssertFalse(pages.retry(nil, online: true))
    }
}
