import XCTest
@testable import MySpeedPuzzling

/// The table of dark-mode.md "Which look a screen has". Android's LookTest has the same rows
final class LookTests: XCTestCase {
    private func look(_ page: Look.Page, light: Bool = false, kept: Look.Setting? = .dark, phone: Bool = false) -> Look {
        Look.of(page: page, addressIsLight: light, remembered: kept, phoneIsDark: phone)
    }

    func testTheAddressWinsOverEverything() {
        XCTAssertEqual(look(.loading, light: true), .light)
        XCTAssertEqual(look(.said(.dark, staysLight: false), light: true, phone: true), .light)
    }

    func testAPageThatStaysLightIsLight() {
        XCTAssertEqual(look(.said(.dark, staysLight: true), phone: true), .light)
    }

    func testASilentPageIsLight() {
        XCTAssertEqual(look(.silent, phone: true), .light)
    }

    func testWhileAPageLoadsTheLastSettingHolds() {
        XCTAssertEqual(look(.loading), .dark)
        XCTAssertEqual(look(.loading, kept: .light, phone: true), .light)
        XCTAssertEqual(look(.loading, kept: .auto, phone: true), .dark)
        XCTAssertEqual(look(.loading, kept: nil, phone: true), .light, "never told anything")
    }

    func testThePagesOwnSettingWinsOverTheKeptOne() {
        XCTAssertEqual(look(.said(.light, staysLight: false), phone: true), .light)
        XCTAssertEqual(look(.said(.auto, staysLight: false), phone: false), .light)
        XCTAssertEqual(look(.said(.auto, staysLight: false), kept: .light, phone: true), .dark)
        XCTAssertEqual(look(.said(.dark, staysLight: false), kept: nil), .dark)
    }

    private func kept(_ page: Look.Page, light: Bool = false) -> Look.Setting? {
        Look.remember(page: page, addressIsLight: light, remembered: .dark)
    }

    func testWhatIsRemembered() {
        XCTAssertEqual(kept(.loading), .dark)
        XCTAssertEqual(kept(.said(.auto, staysLight: false)), .auto)
        XCTAssertEqual(kept(.said(.auto, staysLight: true)), .auto, "only this page is light, the choice stands")
        XCTAssertNil(kept(.silent), "closed on the server: the next start is light")
        XCTAssertEqual(kept(.silent, light: true), .dark, "a page light on purpose may be silent")
    }

    func testWhatAPageSays() {
        XCTAssertEqual(Look.said(setting: "auto", page: ""), .said(.auto, staysLight: false))
        XCTAssertEqual(Look.said(setting: "dark", page: "light"), .said(.dark, staysLight: true))
        XCTAssertNil(Look.said(setting: "sepia", page: ""))
        XCTAssertNil(Look.said(setting: nil, page: nil))
    }
}
