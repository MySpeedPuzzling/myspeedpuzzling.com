import XCTest
@testable import MySpeedPuzzling

/// A tap on the tab in front (TabRetap, AddFlow.swift; docs/features/mobile-apps/native-chrome.md "Tab re-tap"): the same
/// table as Android's AddFlowTest.
final class TabRetapTests: XCTestCase {
    func testOnItsRootEveryTabTapsThePagesRetapLinkOrScrollsToTheTop() {
        // A page with a re-tap link (none since 2026-12-13) → its link; any other root → the top
        for rootIsAddForm in [true, false] {
            XCTAssertEqual(TabRetap.decide(isAddTab: false, atRoot: true, rootIsAddForm: rootIsAddForm), .rootTap)
        }
        // Jan's F11: the Add form scrolls instead of loading again - nothing typed is lost
        XCTAssertEqual(TabRetap.decide(isAddTab: true, atRoot: true, rootIsAddForm: true), .rootTap)
    }

    func testAddsRootThatIsNotTheFormLoadsAgain() {
        // A guest's gate, as before
        XCTAssertEqual(TabRetap.decide(isAddTab: true, atRoot: true, rootIsAddForm: false), .startOver)
    }

    func testDeeperInEveryTabGoesBackToItsRoot() {
        for rootIsAddForm in [true, false] {
            // UIKit pops itself
            XCTAssertEqual(TabRetap.decide(isAddTab: false, atRoot: false, rootIsAddForm: rootIsAddForm), .popToRoot)
            // Add after a save (the recap pushed over the root form): back to the root form, loaded fresh
            XCTAssertEqual(TabRetap.decide(isAddTab: true, atRoot: false, rootIsAddForm: rootIsAddForm), .startOver)
        }
    }

    func testAGuestsQuickActionReplacesTheAddTabsGate() {
        // The Add tab shows only a guest's gate: the quick action's gate (its own words, `for`) takes its place - one gate
        XCTAssertTrue(QuickActionGateRouteDecisionHandler.replacesTheGate(screens: 1, presenting: false, rootIsAddForm: false))
        // A signed-in player's form stays below the stopwatch
        XCTAssertFalse(QuickActionGateRouteDecisionHandler.replacesTheGate(screens: 1, presenting: false, rootIsAddForm: true))
        // A page pushed on the gate, or a sheet over it: pushed as before (the tab's first screen is never swapped then)
        XCTAssertFalse(QuickActionGateRouteDecisionHandler.replacesTheGate(screens: 2, presenting: false, rootIsAddForm: false))
        XCTAssertFalse(QuickActionGateRouteDecisionHandler.replacesTheGate(screens: 1, presenting: true, rootIsAddForm: false))
    }

    func testTheRootTapFollowsOnlyTheMarkedLink() {
        XCTAssertTrue(TabRetap.followLinkScript.contains("a[data-native-tab-retap][href]"))
        XCTAssertTrue(TabRetap.followLinkScript.contains("a.origin!==location.origin"))
        XCTAssertTrue(TabRetap.followLinkScript.contains("return false"))
    }
}
