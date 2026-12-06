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

    func testAnAccountSwitchDropsThePagesBetweenTheRootAndTheReporter() {
        // [You page, old profile, old edit profile, the link's landing]: the root (its URL is the tab's own, loaded again
        // on Back) and the landing stay
        XCTAssertEqual(TabStartOver.keptAfterAccountSwitch(count: 4, reporterAt: 3), [0, 3])
        // Pages pushed above the landing meanwhile are the new account's
        XCTAssertEqual(TabStartOver.keptAfterAccountSwitch(count: 5, reporterAt: 2), [0, 2, 3, 4])
        // Nothing between: nothing to drop
        XCTAssertEqual(TabStartOver.keptAfterAccountSwitch(count: 2, reporterAt: 1), [0, 1])
        XCTAssertEqual(TabStartOver.keptAfterAccountSwitch(count: 1, reporterAt: 0), [0])
    }

    func testASignOutLoadsHomeOnce() {
        let now = Date()
        // The landing went to Home just before the report: the report leaves Home alone (and the other way round)
        XCTAssertTrue(TabStartOver.homeAlreadyLoadsGuestPage(since: now.addingTimeInterval(-0.05), now: now))
        // No landing (signed out elsewhere, the session ended): Home starts over as before
        XCTAssertFalse(TabStartOver.homeAlreadyLoadsGuestPage(since: nil, now: now))
        // A landing of an earlier sign-out says nothing about this one
        XCTAssertFalse(TabStartOver.homeAlreadyLoadsGuestPage(since: now.addingTimeInterval(-TabStartOver.signOutHomeWindow - 1), now: now))
    }

    func testHomeLoadsOnceInEitherOrder() {
        let now = Date()
        var landingFirst = TabStartOver.SignOutHome()
        XCTAssertTrue(landingFirst.landingRoutesHome(now: now))
        XCTAssertFalse(landingFirst.reportRestartsHome(now: now.addingTimeInterval(0.02)))

        var reportFirst = TabStartOver.SignOutHome()
        XCTAssertTrue(reportFirst.reportRestartsHome(now: now))
        XCTAssertFalse(reportFirst.landingRoutesHome(now: now.addingTimeInterval(0.4)))
    }

    func testALandingThatNeverRanLeavesHomeToTheReport() {
        // Review of #626: the landing was proposed, but its work was never run (a transition that could not queue it) -
        // nothing was recorded for it, so the report still starts Home over (before: Home kept the signed-in page)
        var home = TabStartOver.SignOutHome()
        XCTAssertTrue(home.reportRestartsHome(now: Date()))
    }

    func testTheVisitThatClearsTheHiddenMark() {
        // Pull to refresh, Try again, a reload where the player looks: the load is the player's
        XCTAssertTrue(TabStartOver.visitClearsMark(inFront: true))
        // A hidden tab's own load (preload, start-over) keeps it
        XCTAssertFalse(TabStartOver.visitClearsMark(inFront: false))
    }

    func testTheReporterIsNeverStartedOver() {
        for reporter in tabs {
            XCTAssertEqual(TabStartOver.tabsToStartOver(all: tabs, reporter: reporter), tabs.filter { $0 != reporter })
        }
    }
}
