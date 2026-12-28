import HotwireNative
@testable import MySpeedPuzzling
import XCTest

/// The menu under the card without a screen: where things are on the way, what a finger means, where ☰ shows
@MainActor
final class SideMenuMotionTests: XCTestCase {
    private let motion = SideMenuMotion(screenWidth: 390)

    func testTheCardLeavesAStripOfThePage() {
        XCTAssertEqual(motion.width, 312)
        XCTAssertEqual(SideMenuMotion(screenWidth: 320).width, 256)
        XCTAssertEqual(SideMenuMotion(screenWidth: 440).width, 340)
    }

    func testClosedNothingIsMovedAndNothingDimmed() {
        XCTAssertEqual(motion.cardOffset(0), 0)
        XCTAssertEqual(motion.dimming(0), 0)
        XCTAssertLessThan(motion.menuOffset(0), 0)
    }

    func testOpenTheMenuStandsAtTheEdge() {
        XCTAssertEqual(motion.cardOffset(1), motion.width)
        XCTAssertEqual(motion.menuOffset(1), 0)
        XCTAssertEqual(motion.dimming(1), 0.3)
    }

    func testTheCardFollowsTheFingerAndStopsAtItsEnds() {
        XCTAssertEqual(motion.progress(from: 0, dragged: 156), 0.5)
        XCTAssertEqual(motion.progress(from: 1, dragged: -156), 0.5)
        XCTAssertEqual(motion.progress(from: 0, dragged: -50), 0)
        XCTAssertEqual(motion.progress(from: 1, dragged: 50), 1)
    }

    func testASlantedScrollStaysAScroll() {
        XCTAssertFalse(SideMenuMotion.takes(CGPoint(x: 100, y: 90), progress: 0))
        XCTAssertFalse(SideMenuMotion.takes(CGPoint(x: 0, y: -300), progress: 1))
    }

    func testAClosedMenuTakesOnlyTheWayRightAnOpenOneOnlyTheWayLeft() {
        XCTAssertTrue(SideMenuMotion.takes(CGPoint(x: 200, y: 10), progress: 0))
        XCTAssertFalse(SideMenuMotion.takes(CGPoint(x: -200, y: 10), progress: 0))
        XCTAssertTrue(SideMenuMotion.takes(CGPoint(x: -200, y: 10), progress: 1))
        XCTAssertFalse(SideMenuMotion.takes(CGPoint(x: 200, y: 10), progress: 1))
        XCTAssertTrue(SideMenuMotion.takes(CGPoint(x: 200, y: 10), progress: 0.4))
        XCTAssertTrue(SideMenuMotion.takes(CGPoint(x: -200, y: 10), progress: 0.4))
    }

    func testAThrowDecidesElseTheNearerEnd() {
        XCTAssertTrue(SideMenuMotion.opens(progress: 0.1, velocity: 900))
        XCTAssertFalse(SideMenuMotion.opens(progress: 0.9, velocity: -900))
        XCTAssertTrue(SideMenuMotion.opens(progress: 0.6, velocity: -100))
        XCTAssertFalse(SideMenuMotion.opens(progress: 0.4, velocity: 100))
    }

    func testTheSpringTakesOverTheFingersSpeed() {
        XCTAssertEqual(motion.springVelocity(from: 0.5, opens: true, velocity: 312), 2)
        XCTAssertEqual(motion.springVelocity(from: 0.5, opens: false, velocity: -312), 2)
        XCTAssertEqual(motion.springVelocity(from: 0.5, opens: true, velocity: -100), 0, "against its way")
        XCTAssertEqual(motion.springVelocity(from: 1, opens: true, velocity: 500), 0, "already there")
    }

    // MARK: ☰

    private func button(_ id: String, style: String?, side: String = "left") -> NavButtonComponent.Button {
        NavButtonComponent.Button(id: id, title: id, side: side, style: style, iosImage: nil, imageUrl: nil, initials: nil, tab: nil, badge: nil, badgeLabel: nil)
    }

    func testTheMenusSignShowsOnlyOnATabsFirstPageAndNeverInAdd() {
        let buttons = [button("menu", style: "side-menu"), button("home", style: "logo"), button("search", style: nil, side: "right")]
        XCTAssertEqual(NavBarPrefill.visibleButtons(buttons, atTabRoot: true).map(\.id), ["menu", "home", "search"])
        XCTAssertEqual(NavBarPrefill.visibleButtons(buttons, atTabRoot: false).map(\.id), ["search"])
        XCTAssertEqual(NavBarPrefill.visibleButtons(buttons, atTabRoot: true, inAdd: true).map(\.id), ["home", "search"])
    }

    func testTodaysMenuSignStaysOnEveryPage() {
        let buttons = [button("menu", style: nil, side: "right")]
        XCTAssertEqual(NavBarPrefill.visibleButtons(buttons, atTabRoot: false, inAdd: true).map(\.id), ["menu"])
    }

    // MARK: Addresses

    func testTheMenusOwnAddressStaysInTheMenu() throws {
        let site = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com"))
        for path in ["/native/side-menu", "/native/cs/side-menu"] {
            XCTAssertTrue(SideMenuPage.isMenu(site.appendingPathComponent(path), baseURL: site), path)
        }
        for address in ["https://myspeedpuzzling.com/en/faq", "https://myspeedpuzzling.com/native/side-menu/x", "https://example.com/native/side-menu"] {
            XCTAssertFalse(SideMenuPage.isMenu(try XCTUnwrap(URL(string: address)), baseURL: site), address)
        }
    }

    func testOnlyAPageOfOursOpensUnderTheCard() throws {
        let site = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com"))
        func opens(_ address: String, _ properties: PathProperties = [:]) throws -> Bool {
            SideMenu.opensUnderTheCard(VisitProposal(url: try XCTUnwrap(URL(string: address)), options: VisitOptions(), properties: properties), baseURL: site)
        }
        XCTAssertTrue(try opens("https://myspeedpuzzling.com/en/faq"))
        XCTAssertFalse(try opens("https://myspeedpuzzling.com/en/login", ["context": "modal"]), "a sheet comes over the closed card")
        XCTAssertFalse(try opens("https://myspeedpuzzling.com/en/export", ["open_externally": true]))
        XCTAssertFalse(try opens("https://www.instagram.com/myspeedpuzzling"))
    }

    // MARK: The finger's neighbours

    func testARowThatSlidesSidewaysKeepsItsFinger() {
        let root = UIView(frame: CGRect(x: 0, y: 0, width: 390, height: 800))
        let page = UIScrollView(frame: root.bounds)
        page.contentSize = CGSize(width: 390, height: 3000)
        let row = UIScrollView(frame: CGRect(x: 0, y: 100, width: 390, height: 60))
        row.contentSize = CGSize(width: 700, height: 60)
        let pill = UIView()
        root.addSubview(page)
        page.addSubview(row)
        row.addSubview(pill)

        XCTAssertTrue(SideMenu.belongsToSomethingElse(pill, in: root))
        XCTAssertFalse(SideMenu.belongsToSomethingElse(page, in: root), "a page that only scrolls down")
        let bar = UITabBar()
        root.addSubview(bar)
        XCTAssertTrue(SideMenu.belongsToSomethingElse(bar, in: root))
    }

    /// Off until Jan's yes: the app then neither names the menu to the site nor makes it
    func testTheMenuIsOffInThisBuild() {
        XCTAssertFalse(Environment.sideMenuEnabled)
        XCTAssertFalse(Hotwire.config.userAgent.contains("side-menu"))
        XCTAssertNil(SideMenu.shared)
    }
}
