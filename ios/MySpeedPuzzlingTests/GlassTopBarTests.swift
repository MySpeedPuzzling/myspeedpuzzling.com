import WebKit
import XCTest
@testable import MySpeedPuzzling

/// Jan's F14: a tab's page runs under the iOS 26+ Liquid Glass top bar and starts below it at rest; sheets and iOS
/// 17-18 keep the page below the solid bar (GlassTopBar.swift).
final class GlassTopBarTests: XCTestCase {
    func testOnlyATabsScreenRunsUnderTheGlassBar() {
        XCTAssertTrue(GlassTopBar.extendedEdges(presented: false, glass: true).contains(.top))
        XCTAssertFalse(GlassTopBar.extendedEdges(presented: true, glass: true).contains(.top), "a sheet keeps its white top (#585 F4)")
        XCTAssertFalse(GlassTopBar.extendedEdges(presented: false, glass: false).contains(.top), "iOS 17-18: the solid bar")
        // The bottom stays the glass tab bar's business (GlassTabBar), whatever the top does
        for presented in [false, true] {
            for glass in [false, true] {
                XCTAssertEqual(GlassTopBar.extendedEdges(presented: presented, glass: glass).contains(.bottom), GlassTabBar.extendedEdges.contains(.bottom))
            }
        }
    }

    func testTheGlassBarIsTheIOS26Look() {
        if #available(iOS 26.0, *) {
            XCTAssertTrue(GlassTopBar.isAvailable)
            XCTAssertTrue(GlassTopBar.extendedEdges(presented: false).contains(.top))
        } else {
            XCTAssertFalse(GlassTopBar.isAvailable)
            XCTAssertEqual(GlassTopBar.extendedEdges(presented: false), [])
        }
    }

    /// A tab's web screen on iOS 26+ shows the system's own bar in every state - never the white image the other bars
    /// keep (TopBarAppearance), and never two looks swapped mid-transition
    @MainActor func testAGlassScreenGetsTheSystemsBarInEveryState() throws {
        let item = UINavigationItem()
        GlassTopBar.apply(to: item)
        let appearances = [item.standardAppearance, item.scrollEdgeAppearance, item.compactAppearance, item.compactScrollEdgeAppearance]
        for appearance in appearances {
            let appearance = try XCTUnwrap(appearance)
            XCTAssertEqual(appearance, item.standardAppearance, "one look in every state")
            XCTAssertNil(appearance.backgroundImage, "not the white bar of the other screens")
            XCTAssertEqual(appearance, GlassTopBar.make())
        }
    }

    /// Firm only beside the tabs at the top of an iPad's window, and back again when they move or a screen without the bar comes
    @MainActor func testTheEdgeIsFirmOnlyBesideTheTabs() throws {
        guard #available(iOS 26.0, *) else { throw XCTSkip("No glass bar, no edge") }
        let scrollView = WKWebView().scrollView
        XCTAssertNotEqual(scrollView.topEdgeEffect.style, .hard, "WebKit's own")
        for (runsUnderBar, tabsAtTop, firm) in [(true, false, false), (true, true, true), (true, true, true), (true, false, false), (true, true, true), (false, true, false)] {
            GlassTopBar.settleEdge(of: scrollView, runsUnderBar: runsUnderBar, tabsAtTop: tabsAtTop)
            XCTAssertEqual(scrollView.topEdgeEffect.style == .hard, firm, "\(runsUnderBar) \(tabsAtTop)")
        }
    }

    /// One web view serves a whole stack: a screen that does not run under the bar sets 0, never keeps the value of the
    /// screen before it (the mockup's variant 3 started its page a bar's height too low)
    func testTheOverlapIsTheTopSafeAreaOnlyUnderTheBar() {
        XCTAssertEqual(GlassTopBar.overlap(runsUnderBar: true, safeAreaTop: 116), 116, "status bar 62 + bar 54, iPhone 17")
        XCTAssertEqual(GlassTopBar.overlap(runsUnderBar: true, safeAreaTop: 115.67), 116)
        XCTAssertEqual(GlassTopBar.overlap(runsUnderBar: false, safeAreaTop: 116), 0)
        XCTAssertNil(GlassTopBar.overlap(runsUnderBar: true, safeAreaTop: 0), "not laid out yet: the web view keeps its inset, no flip to 0 on a push")
        XCTAssertEqual(GlassTopBar.overlap(runsUnderBar: false, safeAreaTop: 0), 0, "a sheet: always none")
    }

    func testTheScrollInsetAddsOnlyWhatTheScrollViewLacks() {
        XCTAssertEqual(GlassTopBar.scrollInset(overlap: 116, automatic: 0), 116)
        XCTAssertEqual(GlassTopBar.scrollInset(overlap: 116, automatic: 62), 54)
        XCTAssertEqual(GlassTopBar.scrollInset(overlap: 116, automatic: 116), 0)
        XCTAssertEqual(GlassTopBar.scrollInset(overlap: 0, automatic: 62), 0, "never negative")
    }

    /// A tab loaded in the background gets its inset only once shown: its page, still at the top, stays at the top
    func testAPageAtItsTopStaysAtItsTop() {
        XCTAssertTrue(GlassTopBar.isAtTop(offset: 0, adjustedTop: 0), "loaded without the inset")
        XCTAssertTrue(GlassTopBar.isAtTop(offset: -116, adjustedTop: 116))
        XCTAssertTrue(GlassTopBar.isAtTop(offset: -150, adjustedTop: 116), "pulled down (pull-to-refresh)")
        XCTAssertFalse(GlassTopBar.isAtTop(offset: 40, adjustedTop: 0), "scrolled: left where it is")
        XCTAssertFalse(GlassTopBar.isAtTop(offset: -100, adjustedTop: 116))
    }

    /// The ☰ menu lost its close (✕): its screen gets the sheet's web view before it is presented, and the insets must
    /// not load its view then - viewDidLoad would run before the sheet exists and leave the close out
    @MainActor func testTheWebViewArrivingNeverLoadsAScreensView() throws {
        let url = try XCTUnwrap(URL(string: "https://example.com/native/en/menu"))
        let screen = MspWebViewController(url: url)
        screen.edgesForExtendedLayout = GlassTopBar.extendedEdges(presented: true)
        let webView = MspWebView(frame: .zero, configuration: WKWebViewConfiguration())
        screen.visitableView.activateWebView(webView, forVisitable: screen)
        screen.visitableDidActivateWebView(webView)
        XCTAssertFalse(screen.isViewLoaded)

        // Presented as a sheet afterwards, as Hotwire does: the close is there
        let window = UIWindow(frame: CGRect(x: 0, y: 0, width: 402, height: 874))
        let presenter = UIViewController()
        window.rootViewController = presenter
        window.makeKeyAndVisible()
        presenter.present(UINavigationController(rootViewController: screen), animated: false)
        screen.loadViewIfNeeded()
        XCTAssertNotNil(screen.navigationItem.rightBarButtonItem, "the sheet's close (✕)")
        presenter.dismiss(animated: false)
        window.isHidden = true
    }

    func testEnvSafeAreaTopNeverCountsTheBarTwice() {
        // iOS 26.1 reports the whole strip (status bar + bar) on top of a viewport that already begins below the bar
        XCTAssertEqual(GlassTopBar.safeAreaTop(reported: 116, obscured: 116), 0)
        // 27.2 leaves it out already
        XCTAssertEqual(GlassTopBar.safeAreaTop(reported: 0, obscured: 116), 0)
        // A sheet or iOS 17-18: nothing obscured, the safe area stays
        XCTAssertEqual(GlassTopBar.safeAreaTop(reported: 62, obscured: 0), 62)
    }
}
