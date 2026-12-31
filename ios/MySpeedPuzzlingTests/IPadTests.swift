import WebKit
import XCTest
@testable import MySpeedPuzzling

/// What an iPad needs of the shell (docs/features/mobile-apps/ipad.md). CI runs them on an iPhone and on an iPad: some
/// of it is only true on one.
@MainActor
final class IPadTests: XCTestCase {
    private var isPad: Bool { UIDevice.current.userInterfaceIdiom == .pad }

    // MARK: Where the tabs stand

    func testTheTabsAreAtTheTopInAWideWindowOfAnIPadOnly() {
        guard #available(iOS 18.0, *) else {
            XCTAssertFalse(TabsPlace.isAtTop(idiom: .pad, width: .regular), "iPadOS 17 keeps them at the bottom")
            return
        }
        XCTAssertTrue(TabsPlace.isAtTop(idiom: .pad, width: .regular))
        XCTAssertFalse(TabsPlace.isAtTop(idiom: .pad, width: .compact))
        // A large iPhone lying on its side is wide as well
        XCTAssertFalse(TabsPlace.isAtTop(idiom: .phone, width: .regular))
        XCTAssertFalse(TabsPlace.isAtTop(idiom: .phone, width: .compact))
    }

    // MARK: Share

    private let page = CGRect(x: 0, y: 0, width: 1024, height: 1200)

    func testTheShareSheetComesFromTheFingerThatAskedForIt() {
        let place = SharePopover.Place.of(touch: CGPoint(x: 900, y: 300), age: 1, in: page)
        XCTAssertTrue(place.arrow)
        XCTAssertTrue(place.rect.contains(CGPoint(x: 900, y: 300)))
    }

    func testAnOldTouchOrOneOutOfSightMeansTheMiddleWithoutAnArrow() {
        let middle = SharePopover.Place.middle(of: page)
        XCTAssertFalse(middle.arrow)
        XCTAssertEqual(middle.rect.origin, CGPoint(x: 512, y: 600))
        XCTAssertEqual(SharePopover.Place.of(touch: nil, age: 0, in: page), middle)
        XCTAssertEqual(SharePopover.Place.of(touch: CGPoint(x: 900, y: 300), age: 60, in: page), middle)
        XCTAssertEqual(SharePopover.Place.of(touch: CGPoint(x: 900, y: 1500), age: 1, in: page), middle)
    }

    /// On an iPad this ends the app when the source is missing
    func testAShareSheetOfAnIPadIsPresentedWithAndWithoutAWebView() async throws {
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        let window = UIWindow(windowScene: scene)
        let screen = UIViewController()
        let web = WKWebView(frame: scene.screen.bounds)
        window.rootViewController = screen
        window.makeKeyAndVisible()
        screen.view.addSubview(web)
        defer { window.isHidden = true }

        // The third one is in no window
        for webView in [web, nil, WKWebView()] {
            let sheet = SharePopover.make(["A text"], for: screen, web: webView)
            if isPad {
                XCTAssertIdentical(sheet.popoverPresentationController?.sourceView, webView === web ? web : screen.view)
                XCTAssertEqual(sheet.popoverPresentationController?.permittedArrowDirections, [])
            }
            // An iPhone's sheet cannot tell anything about this and takes its time to come
            guard isPad else { continue }
            await withCheckedContinuation { done in screen.present(sheet, animated: false) { done.resume() } }
            XCTAssertIdentical(screen.presentedViewController, sheet)
            await withCheckedContinuation { done in screen.dismiss(animated: false) { done.resume() } }
        }
    }

    // MARK: Search

    /// An iPad shows no Cancel in a search bar, and the screen covers everything
    func testTheSearchScreenHasAWayOutOnEveryDevice() {
        XCTAssertTrue(SearchScreen.needsOwnClose(on: .pad))
        XCTAssertFalse(SearchScreen.needsOwnClose(on: .phone))
    }

    func testTheSearchScreenOfAnIPadShowsItsClose() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        let search = SearchScreen(url: try XCTUnwrap(URL(string: "https://example.com/search")))
        let window = try show(UINavigationController(rootViewController: search))
        defer { window.isHidden = true }
        try await Task.sleep(for: .seconds(1))
        keepPicture(of: window, "search")
        let close = try XCTUnwrap(search.navigationItem.rightBarButtonItem)
        XCTAssertTrue(close.isEnabled)
    }

    // MARK: The strip at the top

    /// Our buttons, the page's name and the search field share the strip with the five tabs - here in German
    func testOurButtonsAndTheTabsDoNotTouch() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        let root = [button("home", "left", style: "logo"), button("search", image: "magnifyingglass"),
                    button("messages", image: "bubble.left.and.bubble.right", badge: 12), button("notifications", image: "bell", badge: 3),
                    button("menu", image: "line.3.horizontal")]
        let inner = [button("search", image: "magnifyingglass"), button("share", image: "square.and.arrow.up"), button("more", image: "ellipsis")]
        for (name, buttons, pageName) in [("a tab", root, nil), ("a page", inner, "Ravensburger Neuschwanstein im Winter 1000 Teile")] {
            let tabs = UITabBarController()
            let stack = UINavigationController(rootViewController: UIViewController())
            stack.topViewController?.view.backgroundColor = .systemBackground
            if pageName != nil {
                let page = UIViewController()
                page.view.backgroundColor = .systemBackground
                stack.pushViewController(page, animated: false)
            }
            let titles = ["Start", "Puzzles", "Hinzufügen", "Community", "Ich"]
            tabs.viewControllers = titles.enumerated().map { index, title in
                let screen = index == 0 ? stack : UIViewController()
                screen.tabBarItem = UITabBarItem(title: title, image: UIImage(systemName: "circle"), selectedImage: nil)
                return screen
            }
            let item = try XCTUnwrap(stack.topViewController).navigationItem
            let data = NavButtonComponent.ConnectData(layout: "no-title", title: "Puzzles", searchPlaceholder: nil, buttons: buttons)
            PageName.show(pageName, of: nil, on: item)
            let items = NavBarItems(data: data, title: "Puzzles")
            items.install(on: item)
            let window = try show(tabs)
            defer { window.isHidden = true }
            try await Task.sleep(for: .seconds(1))
            keepPicture(of: window, "strip of \(name)")

            let strip = try XCTUnwrap(views(in: window) { String(describing: type(of: $0)).contains("FloatingTabBar") }.last, "the tabs at the top")
            let tabsFrame = try XCTUnwrap(views(in: strip) { $0 is UICollectionView }.first ?? strip).convert(strip.bounds, to: window)
            let ours = views(in: stack.navigationBar) { $0 is UIControl && !$0.isHidden && $0.bounds.width > 1 }.map { $0.convert($0.bounds, to: window) }
            XCTAssertGreaterThanOrEqual(ours.count, buttons.count, name)
            let places = "\(name): tabs \(tabsFrame), ours \(ours)"
            print("STRIP", places)
            XCTAssertTrue(ours.allSatisfy { window.bounds.contains($0) }, places)
            XCTAssertFalse(ours.contains { $0.intersects(tabsFrame) }, places)
        }
    }

    private func button(_ id: String, _ side: String = "right", style: String = "icon", image: String? = nil, badge: Int? = nil) -> NavButtonComponent.Button {
        NavButtonComponent.Button(id: id, title: id, side: side, style: style, iosImage: image, imageUrl: nil, initials: nil, tab: nil, badge: badge,
                                  badgeLabel: nil)
    }

    private func show(_ controller: UIViewController) throws -> UIWindow {
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        let window = UIWindow(windowScene: scene)
        window.rootViewController = controller
        window.makeKeyAndVisible()
        window.layoutIfNeeded()
        return window
    }

    private func views(in view: UIView, where fits: (UIView) -> Bool) -> [UIView] {
        (fits(view) ? [view] : []) + view.subviews.flatMap { views(in: $0, where: fits) }
    }

    private func keepPicture(of window: UIWindow, _ name: String) {
        let picture = XCTAttachment(image: UIGraphicsImageRenderer(bounds: window.bounds).image { _ in
            window.drawHierarchy(in: window.bounds, afterScreenUpdates: true)
        })
        picture.name = name
        picture.lifetime = .keepAlways
        add(picture)
    }

    // MARK: The window

    func testTheRootTellsWhenTheWindowGotAnotherSizeAndOnlyThen() {
        let root = RootController(content: UITabBarController())
        var told = 0
        root.onResize = { told += 1 }
        root.view.frame = CGRect(x: 0, y: 0, width: 1024, height: 768)
        root.view.layoutIfNeeded()
        let atFirst = told

        root.view.setNeedsLayout()
        root.view.layoutIfNeeded()
        XCTAssertEqual(told, atFirst)

        root.view.frame.size.width = 507
        root.view.layoutIfNeeded()
        XCTAssertEqual(told, atFirst + 1)
    }

    func testTheMenuIsNeverWiderThanAPhones() {
        XCTAssertEqual(SideMenuMotion(screenWidth: 1376).width, 340)
        XCTAssertEqual(SideMenuMotion(screenWidth: 744).width, 340)
        XCTAssertEqual(SideMenuMotion(screenWidth: 320).width, 256)
    }
}
