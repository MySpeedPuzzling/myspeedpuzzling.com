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

    private let words = ["en": ["Home", "Puzzles", "Add", "Community", "Me"], "de": ["Start", "Puzzles", "Hinzufügen", "Community", "Ich"]]

    /// Our buttons and the page's name share the strip with the five tabs. Drawn at the widths of all iPads (the large one of CI
    /// has room for them), with the tabs at the bottom beside it (TabsPlace.bottomWhereNotAllFits). What does not fit goes behind
    /// "…" and ">", nothing lies over another, and where TabsPlace says that all fits, it does
    func testOurButtonsAndTheTabsInTheStrip() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        for width in [744, 834, 1024] where CGFloat(width) <= scene.screen.bounds.width {
            for (language, titles) in words.sorted(by: { $0.key < $1.key }) {
                for (look, isPage, atTop) in [(Look.light, false, true), (.light, false, false), (.light, true, true), (.light, true, false),
                                              (.dark, false, true), (.dark, false, false), (.dark, true, true), (.dark, true, false)] {
                    let name = "\(width) \(language) \(look == .dark ? "dark" : "light") \(isPage ? "page" : "tab") \(atTop ? "top" : "bottom")"
                    let tabs = UITabBarController()
                    if !atTop { tabs.traitOverrides.horizontalSizeClass = .compact }
                    let stack = try self.stack(page: isPage, pageName: isPage ? "Neuschwanstein im Winter" : nil)
                    tabs.viewControllers = titles.enumerated().map { index, title in
                        let screen = index == 0 ? stack : UIViewController()
                        let images = TabIcons.images(tab: ["home", "puzzles", "add", "community", "profile"][index], look: look)
                        screen.tabBarItem = UITabBarItem(title: title, image: images.idle, selectedImage: images.selected)
                        return screen
                    }
                    BarMiddlePlace.settle(on: try XCTUnwrap(stack.topViewController).navigationItem, tabsAtTop: atTop)
                    let window = try show(tabs, width: CGFloat(width), look: look)
                    defer { window.isHidden = true }
                    try await Task.sleep(for: .milliseconds(700))
                    if !atTop, look == .light { _ = TabBarContrast().update(tabs.tabBar, selectedIndex: 0) }
                    keepPicture(of: window, "strip \(name)")
                    guard atTop, look == .light else { continue }

                    let strip = try XCTUnwrap(views(in: window) { String(describing: type(of: $0)).contains("FloatingTabBar") }.first, "the tabs at the top")
                    let cells = views(in: strip) { $0 is UICollectionViewCell }.map { $0.convert($0.bounds, to: window) }
                    let tabsFrame = cells.reduce(CGRect.null) { $0.union($1) }
                    let ours = views(in: stack.navigationBar) { $0 is UIControl && !$0.isHidden && $0.bounds.height > 27 }.map { $0.convert($0.bounds, to: window) }
                    let right = ours.filter { $0.minX > window.bounds.midX }
                    let fits = TabsPlace.allFits(titles, in: CGFloat(width))
                    let places = "\(name): fits \(fits), \(cells.count) tabs \(tabsFrame), ours \(ours)"
                    print("STRIP", places)
                    XCTAssertGreaterThan(tabsFrame.width, 200, places)
                    XCTAssertTrue(ours.allSatisfy { window.bounds.contains($0) }, places)
                    XCTAssertFalse(ours.contains { $0.intersects(tabsFrame) }, places)
                    if fits, !isPage { XCTAssertGreaterThanOrEqual(right.count, 4, places) }
                }
            }
        }
    }

    func testWhatFitsGoesByTheWordsAndTheWidth() throws {
        let (english, german) = (try XCTUnwrap(words["en"]), try XCTUnwrap(words["de"]))
        for titles in [english, german] {
            XCTAssertFalse(TabsPlace.allFits(titles, in: 744), "the mini upright")
            XCTAssertFalse(TabsPlace.allFits(titles, in: 834), "the 11 inch upright")
            XCTAssertTrue(TabsPlace.allFits(titles, in: 1024), "the 13 inch upright")
        }
        XCTAssertTrue(TabsPlace.allFits(english, in: 920))
        XCTAssertFalse(TabsPlace.allFits(german, in: 920), "longer words")
    }

    /// The tabs change their place while a window is dragged: the screen in front stays what it is, it does not go and come
    func testTheTabsMoveWithoutTakingTheScreenAway() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        final class Screen: UIViewController {
            var log: [String] = []
            override func viewWillAppear(_ animated: Bool) { super.viewWillAppear(animated); log.append("comes") }
            override func viewWillDisappear(_ animated: Bool) { super.viewWillDisappear(animated); log.append("goes") }
        }
        let tabs = MspTabBarController()
        let screen = Screen()
        let stack = UINavigationController(rootViewController: screen)
        tabs.viewControllers = [stack, UIViewController()]
        let window = try show(RootController(content: tabs))
        defer { window.isHidden = true }
        try await Task.sleep(for: .seconds(1))
        XCTAssertTrue(TabsPlace.isAtTop(in: tabs))
        XCTAssertEqual(screen.log, ["comes"])

        for (width, atTop) in [(CGFloat(744), false), (1024, true), (834, false), (1133, true)] {
            tabs.placeTabs(width: width, isWide: true, bottomWhereNotAllFits: true)
            try await Task.sleep(for: .milliseconds(600))
            XCTAssertEqual(TabsPlace.isAtTop(in: tabs), atTop, "\(width)")
            XCTAssertNotNil(screen.view.window, "\(width)")
        }
        print("STRIP moves", screen.log)
        XCTAssertEqual(screen.log, ["comes"])

        // A narrow window has them at the bottom by itself, and switched off nothing is touched
        tabs.placeTabs(width: 500, isWide: false, bottomWhereNotAllFits: true)
        XCTAssertFalse(tabs.traitOverrides.contains(UITraitHorizontalSizeClass.self))
        tabs.placeTabs(width: 744, isWide: true, bottomWhereNotAllFits: false)
        XCTAssertFalse(tabs.traitOverrides.contains(UITraitHorizontalSizeClass.self))
    }

    /// A name or a title would get a row of its own under the tabs, also an empty one
    func testNoEmptyRowUnderTheTabs() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        let tabs = UITabBarController()
        let stack = try self.stack(page: true)
        tabs.viewControllers = [stack, UIViewController()]
        tabs.viewControllers?.forEach { $0.tabBarItem = UITabBarItem(title: "Home", image: UIImage(systemName: "circle"), selectedImage: nil) }
        let window = try show(tabs)
        defer { window.isHidden = true }
        let page = try XCTUnwrap(stack.topViewController)
        try await Task.sleep(for: .seconds(1))
        let withRow = page.view.safeAreaInsets.top

        // As Hotwire after a load
        page.navigationItem.title = "Neuschwanstein im Winter"
        BarMiddlePlace.settle(on: page)
        try await Task.sleep(for: .seconds(1))
        keepPicture(of: window, "no row under the tabs")
        let without = page.view.safeAreaInsets.top
        print("STRIP row", withRow, without)
        XCTAssertLessThan(without, withRow - 30)

        // The name while scrolling does not bring it back
        PageName.show("Neuschwanstein im Winter", of: nil, on: page.navigationItem)
        try await Task.sleep(for: .milliseconds(500))
        XCTAssertEqual(page.view.safeAreaInsets.top, without)

        // The tabs go to the bottom: the name is in the bar
        tabs.traitOverrides.horizontalSizeClass = .compact
        BarMiddlePlace.settle(on: page)
        XCTAssertEqual((page.navigationItem.titleView as? BarMiddle)?.shownName, "Neuschwanstein im Winter")
    }

    func testTheMiddleStepsAsideAndComesBack() throws {
        let item = UINavigationItem(title: "Neuschwanstein im Winter")
        let middle = BarMiddle(spoken: "Puzzle")
        item.titleView = middle

        BarMiddlePlace.settle(on: item, tabsAtTop: false)
        XCTAssertIdentical(item.titleView, middle, "an iPhone: nothing changes")
        XCTAssertNil(item.backButtonTitle)

        BarMiddlePlace.settle(on: item, tabsAtTop: true)
        XCTAssertNil(item.titleView)
        XCTAssertNil(item.title)
        XCTAssertEqual(item.backButtonTitle, "Neuschwanstein im Winter", "the menu of Back")
        XCTAssertTrue(BarMiddlePlace.isAside(on: item))

        BarMiddlePlace.settle(on: item, tabsAtTop: false)
        XCTAssertIdentical(item.titleView, middle)
        XCTAssertEqual(item.title, "Neuschwanstein im Winter")
        XCTAssertNil(item.backButtonTitle)

        // The page's bar is taken away meanwhile: nothing old comes back
        BarMiddlePlace.settle(on: item, tabsAtTop: true)
        BarMiddlePlace.forget(middle, on: item)
        BarMiddlePlace.settle(on: item, tabsAtTop: false)
        XCTAssertNil(item.titleView)
    }

    /// A tab's first screen as the site makes its bar, or a page over it
    private func stack(page: Bool, pageName: String? = nil) throws -> UINavigationController {
        let root = [button("home", "left", style: "logo"), button("search", image: "magnifyingglass"),
                    button("messages", image: "bubble.left.and.bubble.right", badge: 12), button("notifications", image: "bell", badge: 3),
                    button("menu", image: "line.3.horizontal")]
        let inner = [button("search", image: "magnifyingglass"), button("share", image: "square.and.arrow.up"), button("more", image: "ellipsis")]
        let stack = UINavigationController(rootViewController: UIViewController())
        if page { stack.pushViewController(UIViewController(), animated: false) }
        let screen = try XCTUnwrap(stack.topViewController)
        screen.view.backgroundColor = .systemBackground
        let data = NavButtonComponent.ConnectData(layout: "no-title", title: "Puzzles", searchPlaceholder: nil, buttons: page ? inner : root)
        PageName.show(pageName, of: nil, on: screen.navigationItem)
        let items = NavBarItems(data: data, title: "Puzzles")
        items.install(on: screen.navigationItem)
        return stack
    }

    private func button(_ id: String, _ side: String = "right", style: String = "icon", image: String? = nil, badge: Int? = nil) -> NavButtonComponent.Button {
        NavButtonComponent.Button(id: id, title: id, side: side, style: style, iosImage: image, imageUrl: nil, initials: nil, tab: nil, badge: badge,
                                  badgeLabel: nil)
    }

    private func show(_ controller: UIViewController, width: CGFloat? = nil, look: Look = .light) throws -> UIWindow {
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        let window = UIWindow(windowScene: scene)
        if let width { window.frame.size.width = width }
        window.overrideUserInterfaceStyle = look == .dark ? .dark : .light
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
