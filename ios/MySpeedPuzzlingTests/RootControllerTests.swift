import HotwireNative
import WebKit
import XCTest
@testable import MySpeedPuzzling

/// The window's root holds the tab bar controller (RootController). Nothing may be seen of it at rest, and everything that
/// asks the window for the screen in front has to look through it: a wrong answer there is silent (no report of a stuck
/// page, a purchase from the App Store that opens nothing).
@MainActor
final class RootControllerTests: XCTestCase {
    private var window: UIWindow!

    override func setUp() async throws {
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        window = UIWindow(windowScene: scene)
    }

    override func tearDown() async throws {
        window.isHidden = true
        window = nil
    }

    func testAtRestTheContentFillsTheWindowUntouched() {
        let tabs = tabBar(with: [page("home"), page("puzzles")])
        let root = show(tabs)

        XCTAssertEqual(tabs.view.convert(tabs.view.bounds, to: window), window.bounds)
        XCTAssertEqual(tabs.view.safeAreaInsets, window.safeAreaInsets)
        for layer in [root.card, root.clip] {
            XCTAssertTrue(layer.transform.isIdentity)
            XCTAssertFalse(layer.clipsToBounds)
            XCTAssertEqual(layer.layer.cornerRadius, 0)
            XCTAssertEqual(layer.layer.shadowOpacity, 0)
        }
        XCTAssertIdentical(root.childForStatusBarStyle, tabs)
        XCTAssertIdentical(root.childForStatusBarHidden, tabs)
        XCTAssertIdentical(root.childForHomeIndicatorAutoHidden, tabs)
        XCTAssertIdentical(root.childForScreenEdgesDeferringSystemGestures, tabs)
    }

    /// Moved aside, not resized: the page's height and the bars' insets stay, or the page would jump on every opening
    func testMovingTheCardLeavesTheContentsSizeAndInsets() {
        let tabs = tabBar(with: [page("home")])
        let root = show(tabs)
        let size = tabs.view.bounds.size
        let top = tabs.view.safeAreaInsets.top

        root.card.transform = CGAffineTransform(translationX: window.bounds.width * 0.8, y: 0)
        root.view.setNeedsLayout()
        root.view.layoutIfNeeded()

        XCTAssertEqual(tabs.view.bounds.size, size)
        XCTAssertEqual(tabs.view.safeAreaInsets.top, top)
        XCTAssertEqual(tabs.view.convert(CGPoint.zero, to: window).x, window.bounds.width * 0.8, accuracy: 0.5)
    }

    func testOnlyThePageOfTheShownTabIsInFront() {
        let home = page("home"), puzzles = page("puzzles")
        let tabs = tabBar(with: [home, puzzles])
        show(tabs)

        XCTAssertTrue(home.isInFront)
        XCTAssertFalse(puzzles.isInFront)

        tabs.selectedIndex = 1
        window.layoutIfNeeded()
        XCTAssertFalse(home.isInFront)
        XCTAssertTrue(puzzles.isInFront)

        let pushed = page("puzzle")
        puzzles.navigationController?.pushViewController(pushed, animated: false)
        window.layoutIfNeeded()
        XCTAssertFalse(puzzles.isInFront)
        XCTAssertTrue(pushed.isInFront)
    }

    /// The clock above an open photo on an iPad (TopStrip): by the strip's colour while there is one, else the system's choice
    func testTheClockGoesByTheStripOfThePageInFront() throws {
        guard #available(iOS 26.0, *) else { throw XCTSkip("No glass bar, no strip") }
        let home = page("home"), puzzles = page("puzzles")
        let tabs = tabBar(with: [home, puzzles])
        let root = show(tabs)
        let web = MspWebView(frame: .zero, configuration: WKWebViewConfiguration())
        home.visitableView.activateWebView(web, forVisitable: home)
        window.layoutIfNeeded()
        func open(_ colour: String, under bar: CGFloat = 80) {
            web.obscuredContentInsets.top = bar
            web.wearTopStrip(colour)
        }

        open("rgb(0, 0, 0)")
        XCTAssertNil(root.childForStatusBarStyle)
        XCTAssertEqual(root.preferredStatusBarStyle, .lightContent)

        web.obscuredContentInsets.top = 74
        web.moveTopStrip()
        XCTAssertEqual(root.preferredStatusBarStyle, .lightContent, "Turned with the photo open")

        open("rgb(255, 255, 255)")
        XCTAssertEqual(root.preferredStatusBarStyle, .darkContent, "Closed, and the page's own bar stands there")

        open("")
        XCTAssertIdentical(root.childForStatusBarStyle, tabs, "Closed: the system's again")

        open("rgb(0, 0, 0)")
        tabs.selectedIndex = 1
        root.fitClock()
        XCTAssertIdentical(root.childForStatusBarStyle, tabs, "Another tab has no strip")
        tabs.selectedIndex = 0
        window.layoutIfNeeded()
        root.fitClock()
        XCTAssertEqual(root.preferredStatusBarStyle, .lightContent, "Back in the tab with the photo")
    }

    /// A sheet is presented by the root now. The tab bar controller still names it, which half of the app asks for
    func testASheetTakesTheFrontAndGivesItBack() {
        let home = page("home"), menu = page("menu")
        let tabs = tabBar(with: [home])
        show(tabs)
        let sheet = UINavigationController(rootViewController: menu)

        home.navigationController?.present(sheet, animated: false)
        wait { menu.viewIfLoaded?.window != nil }
        XCTAssertFalse(home.isInFront)
        XCTAssertTrue(menu.isInFront)
        XCTAssertIdentical(tabs.presentedViewController, sheet)
        XCTAssertIdentical(home.navigationController?.presentedViewController, sheet)
        XCTAssertNotNil(sheet.presentingViewController)

        // As Hotwire closes it: on the tab's own stack
        home.navigationController?.dismiss(animated: false)
        wait { tabs.presentedViewController == nil }
        XCTAssertTrue(home.isInFront)
    }

    /// The running app (these tests run inside it): what the scene handed over is what the window shows
    func testTheAppHandsItsTabBarToWhoeverOpensPagesFromOutside() throws {
        let roots = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.flatMap(\.windows)
            .compactMap { $0.rootViewController as? RootController }
        let content = try XCTUnwrap(roots.first).content

        XCTAssertIdentical(PurchaseIntentRouter.shared.tabBarController, content)
        XCTAssertIdentical(PushNotifications.shared.tabBarController, content)
        XCTAssertIdentical(RevealedPage.tabBarController, content)
    }

    func testAPurchaseFromTheAppStoreWaitsUntilTheTabsExist() {
        let router = PurchaseIntentRouter()
        router.open(productId: "com.myspeedpuzzling.membership.yearly")

        XCTAssertEqual(router.pending?.query, "plan=yearly")
    }

    // MARK: -

    private func page(_ name: String) -> MspWebViewController {
        MspWebViewController(url: URL(string: "https://example.com/\(name)")!)
    }

    private func tabBar(with pages: [UIViewController]) -> UITabBarController {
        let controller = UITabBarController()
        controller.viewControllers = pages.map { UINavigationController(rootViewController: $0) }
        return controller
    }

    @discardableResult
    private func show(_ content: UIViewController) -> RootController {
        let root = RootController(content: content)
        window.rootViewController = root
        window.isHidden = false
        window.layoutIfNeeded()
        return root
    }

    private func wait(until condition: @escaping @MainActor () -> Bool) {
        let done = expectation(for: NSPredicate { _, _ in MainActor.assumeIsolated { condition() } }, evaluatedWith: nil)
        wait(for: [done], timeout: 10)
    }
}
