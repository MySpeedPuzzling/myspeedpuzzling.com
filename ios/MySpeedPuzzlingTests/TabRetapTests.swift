import XCTest
@testable import MySpeedPuzzling

/// A tap on the tab in front (TabRetap, AddFlow.swift; docs/features/mobile-apps/native-chrome.md "Tab re-tap"): the same
/// table as Android's AddFlowTest.
final class TabRetapTests: XCTestCase {
    func testOnItsRootEveryTabTapsThePagesRetapLinkOrScrollsToTheTop() {
        // The Me tab's You page → the own profile (F9); any other root → the top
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

    func testTheRootTapFollowsOnlyTheMarkedLink() {
        XCTAssertTrue(TabRetap.followLinkScript.contains("a[data-native-tab-retap][href]"))
        XCTAssertTrue(TabRetap.followLinkScript.contains("a.origin!==location.origin"))
        XCTAssertTrue(TabRetap.followLinkScript.contains("return false"))
    }
}
