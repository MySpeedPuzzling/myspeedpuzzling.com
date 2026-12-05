import XCTest
@testable import MySpeedPuzzling

/// TabStartOver: which reports count and which tabs start over after a sign-in, sign-out or account switch (#594,
/// docs/features/mobile-apps/native-chrome.md WP14) - the same rules as Android's AuthStateTrackerTest / TabStartOverTest.
@MainActor
final class TabStartOverTests: XCTestCase {
    private let tabs = ["home", "puzzles", "add", "community", "profile"]

    override func setUp() async throws {
        AuthStateComponent.forget()
    }

    func testAPageInFrontAlwaysCounts() {
        XCTAssertTrue(TabStartOver.counts(inFront: true, appLoadedHidden: false))
        // A preloaded tab tapped while its page still loads: the page the player sees
        XCTAssertTrue(TabStartOver.counts(inFront: true, appLoadedHidden: true))
    }

    func testAPlayersPageCountsAfterAQuickSwitchOfTab() {
        // Signed in from the Profile gate (or out from the You page), then another tab tapped before the page after it
        // connected: hidden now, but not a load the app started there by itself
        XCTAssertTrue(TabStartOver.counts(inFront: false, appLoadedHidden: false))
    }

    func testAPageTheAppLoadedInAHiddenTabByItselfDoesNotCount() {
        // TabPreload / a tab starting over: maybe requested before a sign-in finished
        XCTAssertFalse(TabStartOver.counts(inFront: false, appLoadedHidden: true))
    }

    func testADroppedLateGuestReportLeavesTheSignInStanding() {
        // #594: a cold start by a sign-in link - the preloaded tabs were requested as a guest, the tab in front signed in
        _ = AuthStateComponent.record(signedIn: false)
        XCTAssertTrue(AuthStateComponent.record(signedIn: true, account: "player-a"))
        // The preloaded Puzzles page connects afterwards, hidden, loaded by the app: not recorded - no flip back
        if TabStartOver.counts(inFront: false, appLoadedHidden: true) {
            _ = AuthStateComponent.record(signedIn: false)
        }
        XCTAssertFalse(AuthStateComponent.record(signedIn: true, account: "player-a"))
    }

    func testEveryTabButTheOneThatReportedStartsOver() {
        // Signed in on Profile and stayed there: as before
        XCTAssertEqual(TabStartOver.tabsToStartOver(all: tabs, reporter: "profile"), ["home", "puzzles", "add", "community"])
    }

    func testTheTabInFrontStartsOverWhenAnotherTabReported() {
        // Signed in on Profile, Home tapped before Profile's page reported: Home (in front) is not the reporter, so it
        // starts over - it was excluded as "the tab in front" and kept the guest page; Profile, already right, is kept
        let restarted = TabStartOver.tabsToStartOver(all: tabs, reporter: "profile")
        XCTAssertTrue(restarted.contains("home"))
        XCTAssertFalse(restarted.contains("profile"))
    }

    func testTheReporterIsNeverStartedOver() {
        for reporter in tabs {
            XCTAssertEqual(TabStartOver.tabsToStartOver(all: tabs, reporter: reporter), tabs.filter { $0 != reporter })
        }
    }
}
