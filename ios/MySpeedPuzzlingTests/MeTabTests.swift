import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// A tap on Me from another tab shows the Me menu (MeTab.swift; native-chrome.md "Me always opens the menu"): the same
/// table as Android's MeTabTest.
final class MeTabTests: XCTestCase {
    func testMeGoesBackToItsMenu() {
        XCTAssertTrue(MeTab.goesBackToTheMenu(tab: "profile", screens: 2, moving: false, unsavedWork: false))
        XCTAssertTrue(MeTab.goesBackToTheMenu(tab: "profile", screens: 5, moving: false, unsavedWork: false))
        // The menu is there already: it stays as it was scrolled
        XCTAssertFalse(MeTab.goesBackToTheMenu(tab: "profile", screens: 1, moving: false, unsavedWork: false))
        XCTAssertFalse(MeTab.goesBackToTheMenu(tab: "profile", screens: 0, moving: false, unsavedWork: false))
    }

    func testNotOverWorkThatIsNotSaved() {
        XCTAssertFalse(MeTab.goesBackToTheMenu(tab: "profile", screens: 2, moving: false, unsavedWork: true))
    }

    func testNotDuringAPushOrPop() {
        XCTAssertFalse(MeTab.goesBackToTheMenu(tab: "profile", screens: 2, moving: true, unsavedWork: false))
    }

    func testEveryOtherTabKeepsItsPlace() {
        XCTAssertTrue(HotwireTab.all.map(\.name).contains(MeTab.name))
        for tab in HotwireTab.all where tab.name != MeTab.name {
            XCTAssertFalse(MeTab.goesBackToTheMenu(tab: tab.name, screens: 3, moving: false, unsavedWork: false), tab.name)
        }
    }

    func testTheQuestionIsTheWebsitesFunction() {
        // assets/native_unsaved_work.js
        XCTAssertTrue(MeTab.question.contains("window.mspHasUnsavedWork()"))
    }
}
