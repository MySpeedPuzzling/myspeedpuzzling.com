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

    // MARK: The strip behind the bar while the page is dimmed

    func testThePageSaysTheColourOfTheStripAndNothingElseMovesIt() throws {
        guard #available(iOS 26.0, *) else { throw XCTSkip("No glass bar, no strip") }
        XCTAssertTrue(TopStrip.isNeeded(on: .pad, glass: true))
        XCTAssertFalse(TopStrip.isNeeded(on: .phone, glass: true), "WebKit does it there")

        let web = MspWebView(frame: CGRect(x: 0, y: 0, width: 800, height: 1000), configuration: WKWebViewConfiguration())
        web.wearTopStrip("")
        XCTAssertNil(web.topStrip, "No window, no strip")

        web.obscuredContentInsets.top = 80
        web.wearTopStrip("rgb(160, 164, 171)")
        let strip = try XCTUnwrap(web.topStrip)
        XCTAssertEqual(strip.frame, CGRect(x: 0, y: 0, width: 800, height: 80))
        XCTAssertEqual(strip.backgroundColor, UIColor(red: 160 / 255, green: 164 / 255, blue: 171 / 255, alpha: 1))
        XCTAssertFalse(strip.isHidden)
        XCTAssertFalse(strip.isUserInteractionEnabled, "A tap goes to the page")

        web.obscuredContentInsets.top = 74
        web.moveTopStrip()
        XCTAssertEqual(strip.frame.height, 74, "Turned with a window open")

        web.wearTopStrip("")
        XCTAssertTrue(strip.isHidden)
        web.wearTopStrip("rgb(0, 0, 0)")
        web.load(URLRequest(url: try XCTUnwrap(URL(string: "about:blank"))))
        XCTAssertTrue(strip.isHidden, "Another page: its own window says its own colour")
    }

    func testOnlyAWholeColourCounts() {
        for said in ["", "rgb(1, 2)", "rgb(1, 2, 300)", "rgba(1, 2, 3, .5)", "white", "rgb(a, b, c)"] {
            XCTAssertNil(TopStrip.colour(of: said), said)
        }
    }

    /// Whatever lies there: a photo's black, its fade, a dim, the page's own bar in the light and the dark look
    func testTheClockFitsTheStrip() throws {
        for (said, clock) in [("rgb(0, 0, 0)", UIStatusBarStyle.lightContent), ("rgb(23, 25, 33)", .lightContent), ("rgb(117, 117, 117)", .lightContent),
                              ("rgb(119, 119, 119)", .darkContent), ("rgb(160, 164, 171)", .darkContent), ("rgb(255, 255, 255)", .darkContent)] {
            XCTAssertEqual(TopStrip.clock(on: try XCTUnwrap(TopStrip.colour(of: said))), clock, said)
        }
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

    /// iOS asks again some seconds after the sheet opened, with nothing turned
    func testTheShareSheetLeavesTheFingerOnlyWhenThePageGotAnotherSize() {
        XCTAssertNil(SharePopover.Place.again(in: page, placedIn: page.size))
        let turned = CGRect(x: 0, y: 0, width: 1200, height: 1024)
        XCTAssertEqual(SharePopover.Place.again(in: turned, placedIn: page.size), .middle(of: turned))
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

    private let languages = ["en", "cs", "de", "es", "fr", "ja"]
    /// `native_app.welcome.sign_in` of the site: a guest's bar has it in words
    private let signIn = ["en": "Sign in", "cs": "Přihlásit se", "de": "Anmelden", "es": "Iniciar sesión", "fr": "Se connecter", "ja": "サインイン"]

    /// The app's own words, so a longer one is measured too
    private func words(_ language: String) throws -> [String] {
        let bundle = try XCTUnwrap(Bundle.main.path(forResource: language, ofType: "lproj").flatMap(Bundle.init(path:)), language)
        return try ["home", "puzzles", "add", "community", "profile"].map { tab in
            let word = bundle.localizedString(forKey: "tab.\(tab)", value: nil, table: nil)
            return try XCTUnwrap(word == "tab.\(tab)" ? nil : word, "\(language) \(tab)")
        }
    }

    /// Our buttons share the strip with the five tabs. Drawn at the widths of all iPads (the large one of CI has room for them), at
    /// the top and at the bottom, with both badges
    func testPicturesOfTheTabsAtTheTopAndAtTheBottom() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        NavBadgeStore.shared.update(["messages": 2, "notifications": 12])
        defer { NavBadgeStore.shared.update(["messages": 0, "notifications": 0]) }
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        for width in [744, 834, 1024] where CGFloat(width) <= scene.screen.bounds.width {
            for language in ["en", "de"] {
                for (look, isPage, atTop) in [(Look.light, false, true), (.light, false, false), (.light, true, true), (.light, true, false),
                                              (.dark, false, true), (.dark, false, false), (.dark, true, true), (.dark, true, false)] {
                    let (tabs, _) = try self.tabs(language, bar: isPage ? .page : .tab, atTop: atTop, look: look)
                    let window = try show(tabs, width: CGFloat(width), look: look)
                    defer { window.isHidden = true }
                    try await Task.sleep(for: .milliseconds(700))
                    if !atTop, look == .light { _ = TabBarContrast().update(tabs.tabBar, selectedIndex: 0) }
                    keepPicture(of: window, "strip \(width) \(language) \(look == .dark ? "dark" : "light") \(isPage ? "page" : "tab") \(atTop ? "top" : "bottom")")
                }
            }
        }
    }

    /// At TabsPlace.topFrom all fits in each of the six languages, for a player, inside a tab and for a guest: the system hides
    /// nothing behind "…" or ">" and nothing touches. Fails: a word got longer, measure anew (ipad.md "The strip at the top")
    func testAllFitsInEveryLanguageWhereTheTabsGoToTheTop() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        NavBadgeStore.shared.update(["messages": 12, "notifications": 12])
        defer { NavBadgeStore.shared.update(["messages": 0, "notifications": 0]) }
        let scene = try XCTUnwrap(UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first)
        try XCTSkipIf(scene.screen.bounds.width < 1024, "Needs the large iPad's room")
        for language in languages {
            for bar in [Bar.tab, .page, .guest] {
                let fits = try await allFits(language, bar, width: TabsPlace.topFrom)
                XCTAssertTrue(fits, "\(language) \(bar): something is hidden")
            }
        }
        // The look for it is not blind
        for (language, bar, width) in [("de", Bar.tab, CGFloat(744)), ("fr", .tab, 744), ("fr", .guest, 840)] {
            let fits = try await allFits(language, bar, width: width)
            XCTAssertFalse(fits, "\(language) \(bar) \(width): too narrow")
        }
    }

    @available(iOS 18.0, *)
    private func allFits(_ language: String, _ bar: Bar, width: CGFloat) async throws -> Bool {
        // A new one each time: the system keeps what it has hidden while a window grows
        let (tabs, stack) = try self.tabs(language, bar: bar, atTop: true, look: .light)
        let window = try show(tabs, width: width)
        defer { window.isHidden = true }
        try await Task.sleep(for: .milliseconds(400))
        let fits = try isComplete(window, stack)
        keepPicture(of: window, "fits \(language) \(bar) \(Int(width)) \(fits ? "all" : "not all")")
        return fits
    }

    /// No "…" of the system (its glyph is the only flat one), no ">" (the tabs' row would scroll), and all apart
    private func isComplete(_ window: UIWindow, _ stack: UINavigationController) throws -> Bool {
        let strip = try XCTUnwrap(views(in: window) { String(describing: type(of: $0)).contains("FloatingTabBar") }.first, "the tabs at the top")
        let row = try XCTUnwrap(views(in: strip) { $0 is UICollectionView }.first as? UICollectionView)
        let ours = views(in: stack.navigationBar) { $0 is UIControl && !$0.isHidden && $0.bounds.width > 20 }.map { $0.convert($0.bounds, to: window) }
        let isCut = row.contentSize.width > row.bounds.width + 1
        let hides = ours.contains { $0.height < 12 }
        let tabs = views(in: strip) { $0 is UICollectionViewCell }.map { $0.convert($0.bounds, to: window) }.reduce(CGRect.null) { $0.union($1) }
        return !isCut && !hides && !ours.contains { $0.height > 27 && $0.intersects(tabs) }
    }

    func testAMiniAndAnElevenInchHeldUprightHaveTheTabsAtTheBottom() {
        for width in [CGFloat(744), 768, 810, 820, 834] {
            XCTAssertTrue(TabsPlace.isHeldAtBottom(width: width, isWide: true), "\(width) upright")
        }
        for width in [CGFloat(1024), 1032, 1080, 1133, 1180, 1210, 1376] {
            XCTAssertFalse(TabsPlace.isHeldAtBottom(width: width, isWide: true), "\(width): the 13 inch, or on its side")
        }
        XCTAssertFalse(TabsPlace.isHeldAtBottom(width: 500, isWide: false), "narrow: at the bottom by itself")
    }

    /// The tabs change their place while a window is dragged: the screen in front stays what it is, it does not go and come
    func testTheTabsMoveWithTheWindowWithoutTakingTheScreenAway() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        final class Screen: UIViewController {
            var log: [String] = []
            override func viewWillAppear(_ animated: Bool) { super.viewWillAppear(animated); log.append("comes") }
            override func viewWillDisappear(_ animated: Bool) { super.viewWillDisappear(animated); log.append("goes") }
        }
        let tabs = MspTabBarController()
        let screen = Screen()
        tabs.viewControllers = [UINavigationController(rootViewController: screen), UIViewController()]
        let window = try show(RootController(content: tabs), width: 744)
        defer { window.isHidden = true }
        let widest = try XCTUnwrap(window.windowScene).screen.bounds.width

        for width in [CGFloat(744), 1024, 834, 1024, 744] where width <= widest {
            window.frame.size.width = width
            window.layoutIfNeeded()
            try await Task.sleep(for: .milliseconds(600))
            XCTAssertEqual(TabsPlace.isAtTop(in: tabs), width == 1024, "\(width)")
            XCTAssertNotNil(screen.view.window, "\(width)")
        }
        print("STRIP moves", screen.log)
        XCTAssertEqual(screen.log, ["comes"])
    }

    /// A name or a title would get a row of its own under the tabs, also an empty one
    func testNoEmptyRowUnderTheTabs() async throws {
        try XCTSkipUnless(isPad, "An iPad only")
        guard #available(iOS 18.0, *) else { throw XCTSkip("The tabs are at the bottom") }
        let tabs = UITabBarController()
        let stack = try self.stack(.page)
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

    /// The bars of templates/native/_nav_buttons.html.twig for an app with the menu under the card
    private enum Bar { case tab, page, guest }

    @available(iOS 18.0, *)
    private func tabs(_ language: String, bar: Bar, atTop: Bool, look: Look) throws -> (UITabBarController, UINavigationController) {
        let tabs = UITabBarController()
        if !atTop { tabs.traitOverrides.horizontalSizeClass = .compact }
        let stack = try stack(bar, signIn: signIn[language] ?? "?", pageName: bar == .page ? "Neuschwanstein im Winter" : nil)
        tabs.viewControllers = try words(language).enumerated().map { index, title in
            let screen = index == 0 ? stack : UIViewController()
            let images = TabIcons.images(tab: ["home", "puzzles", "add", "community", "profile"][index], look: look)
            screen.tabBarItem = UITabBarItem(title: title, image: images.idle, selectedImage: images.selected)
            return screen
        }
        BarMiddlePlace.settle(on: try XCTUnwrap(stack.topViewController).navigationItem, tabsAtTop: atTop)
        return (tabs, stack)
    }

    private var kept: [NavBarItems] = []

    private func stack(_ bar: Bar, signIn: String = "Sign in", pageName: String? = nil) throws -> UINavigationController {
        let left = [button("menu", "left", style: "side-menu", image: "line.3.horizontal"), button("home", "left", style: "logo")]
        let search = button("search", image: "magnifyingglass")
        let mine = [button("messages", image: "bubble.left.and.bubble.right", badge: 0), button("notifications", image: "bell", badge: 0)]
        let buttons = switch bar {
        case .tab: left + [search] + mine
        case .page: [search] + mine
        case .guest: left + [search, button("account", title: signIn, style: "text")]
        }
        let stack = UINavigationController(rootViewController: UIViewController())
        if bar == .page { stack.pushViewController(UIViewController(), animated: false) }
        let screen = try XCTUnwrap(stack.topViewController)
        screen.view.backgroundColor = .systemBackground
        PageName.show(pageName, of: nil, on: screen.navigationItem)
        let items = NavBarItems(data: NavButtonComponent.ConnectData(layout: "no-title", title: "Puzzles", searchPlaceholder: nil, buttons: buttons), title: "Puzzles")
        items.install(on: screen.navigationItem)
        items.showBadges()
        kept.append(items)
        return stack
    }

    private func button(_ id: String, _ side: String = "right", title: String? = nil, style: String = "icon", image: String? = nil, badge: Int? = nil) -> NavButtonComponent.Button {
        NavButtonComponent.Button(id: id, title: title ?? id, side: side, style: style, iosImage: image, imageUrl: nil, initials: nil, tab: nil, badge: badge,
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
