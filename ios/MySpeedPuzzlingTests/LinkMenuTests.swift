import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// The long-press link menu's decisions (LinkMenu.swift; Android LinkMenuUrlsTest)
final class LinkMenuTests: XCTestCase {
    private let base = URL(string: "https://myspeedpuzzling.com")!

    private func offers(_ link: String, off: Set<String> = []) -> Bool {
        LinkMenu.offersMenu(for: URL(string: link)!, baseURL: base) { off.contains($0.path) }
    }

    func testALinkToAPageOfTheSiteOrAnotherSiteGetsTheMenu() {
        XCTAssertTrue(offers("https://myspeedpuzzling.com/en/puzzle/018d0003-0000-0000-0000-000000000001"))
        XCTAssertTrue(offers("https://example.com/some/page"))
        XCTAssertTrue(offers("http://example.com/"))
    }

    func testOnlyWebAddressesGetIt() {
        XCTAssertFalse(offers("mailto:support@myspeedpuzzling.com"))
        XCTAssertFalse(offers("tel:+420123456789"))
        XCTAssertFalse(offers("javascript:void(0)"))
        XCTAssertFalse(offers("com.myspeedpuzzling.app:/native-auth?token=x"))
    }

    func testThePathConfigurationSwitchesItOffForTheSitesOwnLinksOnly() {
        XCTAssertFalse(offers("https://myspeedpuzzling.com/logout", off: ["/logout"]))
        // Another site's path that looks the same is not ours
        XCTAssertTrue(offers("https://example.com/logout", off: ["/logout"]))
        // Another port of the same host (a local server) is another site
        XCTAssertTrue(offers("https://myspeedpuzzling.com:8443/logout", off: ["/logout"]))
    }

    func testTheSharedAddressLeavesOutTheAppsFlowParameters() {
        func shareable(_ link: String) -> String {
            LinkMenu.shareableURL(URL(string: link)!, baseURL: base).absoluteString
        }

        XCTAssertEqual(shareable("https://myspeedpuzzling.com/en/player/abc?return=/en/puzzle/x&return_title=Puzzle"), "https://myspeedpuzzling.com/en/player/abc")
        XCTAssertEqual(shareable("https://myspeedpuzzling.com/en/puzzles?search=moon&return=/en/hub"), "https://myspeedpuzzling.com/en/puzzles?search=moon")
        XCTAssertEqual(shareable("https://myspeedpuzzling.com/en/events#upcoming"), "https://myspeedpuzzling.com/en/events#upcoming")
        // Another site keeps its address as it is
        XCTAssertEqual(shareable("https://example.com/a?return=b"), "https://example.com/a?return=b")
    }

    /// The bundled path configuration (a copy of the server's, BundledPathConfigurationTest) switches the menu off for
    /// the sign-in funnel, secrets and the app's own pages - and leaves it on for ordinary pages
    func testTheBundledPathConfigurationSwitchesItOffWhereTheServerSays() throws {
        let file = try XCTUnwrap(Bundle.main.url(forResource: "path-configuration", withExtension: "json"))
        let configuration = PathConfiguration(sources: [.file(file)])
        func off(_ path: String) -> Bool {
            configuration.properties(for: URL(string: "https://myspeedpuzzling.com" + path)!)["link_menu"] as? Bool == false
        }

        XCTAssertTrue(off("/login"))
        XCTAssertTrue(off("/logout"))
        XCTAssertTrue(off("/password-reset/abc123"))
        XCTAssertTrue(off("/native/en/menu"))
        XCTAssertTrue(off("/en/unsubscribe?_hash=abc&_expiration=1"))
        XCTAssertFalse(off("/en/puzzle/018d0003-0000-0000-0000-000000000001"))
        XCTAssertFalse(off("/en/puzzles?search=code"))
    }
}
