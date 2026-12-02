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
}
