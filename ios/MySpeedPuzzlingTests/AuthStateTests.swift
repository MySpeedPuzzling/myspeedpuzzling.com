import XCTest
@testable import MySpeedPuzzling

/// AuthStateComponent.record: when every other tab starts over (docs/features/mobile-apps/native-chrome.md, WP14).
@MainActor
final class AuthStateTests: XCTestCase {
    override func setUp() async throws {
        AuthStateComponent.forget()
    }

    func testTheFirstReportIsOnlyTheBaseline() {
        XCTAssertFalse(AuthStateComponent.record(signedIn: true, account: "player-a"))
    }

    func testSignInAndOutAreChanges() {
        _ = AuthStateComponent.record(signedIn: false)
        XCTAssertTrue(AuthStateComponent.record(signedIn: true, account: "player-a"))
        XCTAssertFalse(AuthStateComponent.record(signedIn: true, account: "player-a"))
        XCTAssertTrue(AuthStateComponent.record(signedIn: false))
    }

    func testAnotherAccountIsAChangeToo() {
        _ = AuthStateComponent.record(signedIn: true, account: "player-a")
        // The e-mailed sign-in link of another address: signed in before and after
        XCTAssertTrue(AuthStateComponent.record(signedIn: true, account: "player-b"))
        XCTAssertFalse(AuthStateComponent.record(signedIn: true, account: "player-b"))
        // A page that names no account (rendered before the server sent it) changes nothing
        XCTAssertFalse(AuthStateComponent.record(signedIn: true, account: nil))
        XCTAssertFalse(AuthStateComponent.record(signedIn: true, account: "player-b"))
    }

    func testOnlyAnotherAccountIsAnAccountSwitch() {
        XCTAssertEqual(AuthStateComponent.change(signedIn: false), .none)
        // A sign-in (from a guest) and a sign-out are state changes - the tab's earlier pages stay
        XCTAssertEqual(AuthStateComponent.change(signedIn: true, account: "player-a"), .state)
        XCTAssertEqual(AuthStateComponent.change(signedIn: true, account: "player-a"), .none)
        // The e-mailed link of another address: the reporter's tab drops player-a's pages
        XCTAssertEqual(AuthStateComponent.change(signedIn: true, account: "player-b"), .account)
        XCTAssertEqual(AuthStateComponent.change(signedIn: true, account: nil), .none)
        XCTAssertEqual(AuthStateComponent.change(signedIn: false), .state)
    }
}
