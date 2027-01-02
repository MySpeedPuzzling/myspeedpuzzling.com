import HotwireNative
import UIKit
import WebKit

/// The bottom tab bar's look (Jan's pick 2026-12-03, proposal C - docs/features/mobile-apps/native-chrome.md "Tab bar"):
/// the system UITabBar (Liquid Glass on iOS 26+, the classic bar before), Phosphor outlines in grey when idle, the
/// filled glyph in a deeper coral when selected, Add as a brand-coral disc (an untinted image - still a normal tab with
/// its label), the player's picture on Profile with a coral ring when selected. In the dark all of it is purple.
/// Icons: Assets.xcassets `Tab*` (tools/store-assets/tabs/build_tab_icons.py; Phosphor, MIT - LICENSE-phosphor.txt),
/// except Puzzles: Apple's SF Symbol `puzzlepiece` / `puzzlepiece.fill` (Jan 2026-12-06 - the system's own piece; SF
/// Symbols may be used on Apple platforms only, so Android and the website draw Lucide's `puzzle` - TabSymbol below).
enum TabBarStyle {
    /// Idle icons (and labels where the bar honours it - not the Liquid Glass bar): the site's $gray-700, 7.4:1 on white
    static let idle = Palette.tabIdle

    /// The selected icon (and the picture's ring): 3.2:1 on the lozenge - graphics need 3:1 (brand coral is 2.3:1); with
    /// Increase Contrast the label's colour
    static let selectedIcon = UIColor { traits in
        (traits.accessibilityContrast == .high ? selectedLabel : Palette.tabSelected).resolvedColor(with: traits)
    }

    /// The selected label: 4.6:1 on the lozenge, AA for its 10 pt text (Jan 2026-12-03: darker than the icon). It is the
    /// bar's tint, so the system draws the label in it; the selected glyphs carry their own colour (TabIcons)
    static let selectedLabel = Palette.tabSelectedName

    static func applyAppearance() {
        UITabBar.appearance().tintColor = selectedLabel
        // The classic bar (iOS 17-18) greys idle icons and labels by these; the Liquid Glass bar ignores both (seen in
        // the simulator, iOS 26.1 and 27.2), so there the idle glyph carries the grey itself (TabIcons) and the idle
        // label stays the system's
        UITabBar.appearance().unselectedItemTintColor = idle
        UITabBarItem.appearance().setTitleTextAttributes([.foregroundColor: idle], for: .normal)
        UITabBarItem.appearance().setTitleTextAttributes([.foregroundColor: selectedLabel], for: .selected)
    }
}

/// Which image each tab shows. Pure, so the choice is unit-tested (TabBarTests); MspTabBarController applies it.
enum TabIcons {
    /// What this iOS can do with a selected image:
    /// - `selectedImage` (26.1+): UITab.selectedImage - outline in grey when idle, fill in the icon coral when selected;
    /// - `tintOnly` (18.0-26.0): UITab has no selected image there - the outline in both states, tinted by the bar
    ///   (the label's darker coral when selected);
    /// - `tabBarItem` (17): UITabBarItem.selectedImage - outline tinted by the bar, fill in the icon coral.
    enum Strategy: Equatable {
        case selectedImage, tintOnly, tabBarItem

        /// `UITab.selectedImage` (iOS 26.1+) is missing from the iOS 26.5 SDK CI builds with (Xcode 26.6), so it is set by name
        static let selectedImageSetter = NSSelectorFromString("setSelectedImage:")

        static var current: Strategy {
            if #available(iOS 18.0, *), UITab.instancesRespond(to: selectedImageSetter) { return .selectedImage }
            if #available(iOS 18.0, *) { return .tintOnly }
            return .tabBarItem
        }
    }

    /// How an image is drawn: a template the bar tints, the glyph already in the idle grey or the selected icon coral
    /// (the bar's tint is the label's darker coral), or its own colours
    enum Rendering: Hashable {
        case template, idleGrey, selectedCoral, original
    }

    /// Where an image comes from: an image set of Assets.xcassets, or an SF Symbol drawn by TabSymbol
    enum Source: Hashable {
        case asset, symbol
    }

    struct Choice: Hashable {
        /// The image set's name, or the symbol's name
        let asset: String
        let rendering: Rendering
        var source: Source = .asset
    }

    /// Tabs drawn with an SF Symbol instead of an image set: outline when idle, fill when selected
    static let symbols: [String: (idle: String, selected: String)] = [
        "puzzles": ("puzzlepiece", "puzzlepiece.fill"),
    ]

    /// A tab's (`home`, `puzzles`, ...) idle image and selected image (nil = the system shows the idle one, tinted).
    /// Add is the same disc in both states (the lozenge and the label mark it). Profile here = a guest's icon; a
    /// player's picture replaces it (ProfileTabAvatar).
    static func choice(tab: String, strategy: Strategy) -> (idle: Choice, selected: Choice?) {
        let base = "Tab" + tab.prefix(1).uppercased() + tab.dropFirst()
        if tab == "add" {
            let disc = Choice(asset: base, rendering: .original)
            return (disc, strategy == .tintOnly ? nil : disc)
        }
        let (idleName, selectedName, source): (String, String, Source) = symbols[tab].map { ($0.idle, $0.selected, .symbol) }
            ?? (base, base + "Selected", .asset)
        switch strategy {
        case .selectedImage:
            return (Choice(asset: idleName, rendering: .idleGrey, source: source), Choice(asset: selectedName, rendering: .selectedCoral, source: source))
        case .tintOnly:
            return (Choice(asset: idleName, rendering: .template, source: source), nil)
        case .tabBarItem:
            return (Choice(asset: idleName, rendering: .template, source: source), Choice(asset: selectedName, rendering: .selectedCoral, source: source))
        }
    }

    /// One instance per asset, rendering and look, so a refresh sees what did not change
    nonisolated(unsafe) private static var cache: [Look: [Choice: UIImage]] = [:]

    static func image(_ choice: Choice, look: Look = .light) -> UIImage? {
        if let image = cache[look]?[choice] { return image }
        let base = switch choice.source {
        // Its own colours: one picture for each look. One that holds both shows always the light one in the glass bar
        case .asset: UIImage(named: choice.rendering == .original && look == .dark ? choice.asset + "Dark" : choice.asset)
        case .symbol: TabSymbol.image(named: choice.asset)
        }
        guard let asset = base else { return nil }
        let image = switch choice.rendering {
        case .template: asset.withRenderingMode(.alwaysTemplate)
        case .idleGrey: tinted(asset, TabBarStyle.idle, look)
        case .selectedCoral: tinted(asset, TabBarStyle.selectedIcon, look)
        case .original: asset.withRenderingMode(.alwaysOriginal)
        }
        cache[look, default: [:]][choice] = image
        return image
    }

    private static func tinted(_ asset: UIImage, _ colour: UIColor, _ look: Look) -> UIImage {
        asset.withTintColor(colour.resolvedColor(with: UITraitCollection(userInterfaceStyle: look.style)), renderingMode: .alwaysOriginal)
    }

    static func images(tab: String, strategy: Strategy = .current, look: Look = .light) -> (idle: UIImage?, selected: UIImage?) {
        let choice = choice(tab: tab, strategy: strategy)
        return (image(choice.idle, look: look), choice.selected.flatMap { image($0, look: look) })
    }
}

/// An SF Symbol drawn the way the image sets are cut (build_tab_icons.py): a 26.25 pt square whose bottom edge is the
/// symbol's visible bottom, the symbol centred across it - so it ends on the glyphs' line (one icon -> label gap on all
/// five tabs) whatever padding the symbol's own image carries. Drawn, not handed to the bar as a symbol: the bar would
/// place a symbol by its baseline, not by its ink. Size and weight chosen on the simulator next to the Phosphor
/// glyphs (house, users - 1.9 pt lines, ~24 pt tall): no bigger, no heavier.
enum TabSymbol {
    static let canvas: CGFloat = 26.25
    static let pointSize: CGFloat = 19
    static let weight: UIImage.SymbolWeight = .medium

    static func image(named name: String) -> UIImage? {
        let configuration = UIImage.SymbolConfiguration(pointSize: pointSize, weight: weight)
        guard let symbol = UIImage(systemName: name, withConfiguration: configuration)?
            .withTintColor(.black, renderingMode: .alwaysOriginal) else { return nil }
        let format = UIGraphicsImageRendererFormat.preferred()
        let probe = UIGraphicsImageRenderer(size: symbol.size, format: format).image { _ in symbol.draw(at: .zero) }
        guard let ink = inkBounds(of: probe) else { return nil }
        // As tall as the image sets (in whole pixels - the renderer rounds up); wider when the symbol is (the bar
        // centres the image across the tab)
        let height = (canvas * format.scale).rounded(.up) / format.scale
        let width = max(canvas, (ink.width + 1).rounded(.up))
        let image = UIGraphicsImageRenderer(size: CGSize(width: width, height: height), format: format).image { _ in
            symbol.draw(at: CGPoint(x: (width - ink.width) / 2 - ink.minX, y: height - ink.maxY))
        }
        return image.withRenderingMode(.alwaysTemplate)
    }

    /// The part of the image that is drawn (alpha at least half), in points
    static func inkBounds(of image: UIImage) -> CGRect? {
        guard let cgImage = image.cgImage else { return nil }
        let width = cgImage.width, height = cgImage.height
        var pixels = [UInt8](repeating: 0, count: width * height * 4)
        let drawn = pixels.withUnsafeMutableBytes { buffer -> Bool in
            guard let context = CGContext(data: buffer.baseAddress, width: width, height: height, bitsPerComponent: 8,
                                          bytesPerRow: width * 4, space: CGColorSpaceCreateDeviceRGB(),
                                          bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue) else { return false }
            context.draw(cgImage, in: CGRect(x: 0, y: 0, width: width, height: height))
            return true
        }
        guard drawn else { return nil }
        var minX = width, minY = height, maxX = -1, maxY = -1
        for y in 0..<height {
            for x in 0..<width where pixels[(y * width + x) * 4 + 3] >= 128 {
                minX = min(minX, x); maxX = max(maxX, x)
                minY = min(minY, y); maxY = max(maxY, y)
            }
        }
        guard maxX >= 0 else { return nil }
        // The buffer's first row is the image's top row
        let scale = image.scale
        return CGRect(x: CGFloat(minX) / scale, y: CGFloat(minY) / scale,
                      width: CGFloat(maxX - minX + 1) / scale, height: CGFloat(maxY - minY + 1) / scale)
    }
}

extension MspTabBarController {
    /// Images of the tabs Hotwire creates in `load()` (`MspTabBarController.tabs`), put in before the tabs reach the bar.
    /// Hotwire's makeTab passes no selected image on iOS 18+, and changing a UITab's `image` / `selectedImage` once it
    /// is in the bar breaks the iOS 26.1 Liquid Glass bar: every label is pushed down and cut to "Puz…" (simulator).
    @available(iOS 18.0, *)
    func prepare(_ tabs: [UITab]) {
        let strategy = TabIcons.Strategy.current
        for (index, tab) in tabs.enumerated() where index < HotwireTab.all.count {
            let (idle, selected) = images(at: index, strategy: strategy)
            tab.image = idle
            if strategy == .selectedImage { tab.setValue(selected, forKey: "selectedImage") }
        }
    }

    /// Another language was chosen in the menu. Unlike an image (above), a title changes safely while the tab is in the bar
    /// (simulator, iOS 26.1 and 27.2)
    func refreshTitles() {
        for (index, tab) in HotwireTab.all.enumerated() {
            let title = HotwireTab.title(tab.name)
            guard let item = navigator(for: tab)?.rootViewController.tabBarItem else { continue }
            if #available(iOS 18.0, *), tabs.indices.contains(index) {
                tabs[index].title = title
                tabs[index].accessibilityLabel = title
            } else {
                item.title = title
            }
            // Said by name: from the second change on VoiceOver kept the name before (iOS 26.1 and 27.2)
            item.accessibilityLabel = title
        }
    }

    /// The Profile tab's picture changed (or went back to a guest's icon). iOS 26.1+ through the tab's UITabBarItem,
    /// which the glass bar shows without the broken layout (simulator, 26.1 and 27.2); iOS 18.0-26.0 through
    /// `UITab.image` as before this change; iOS 17 has only the item.
    func refreshProfileImage() {
        guard let index = HotwireTab.all.firstIndex(where: { $0.url.lastPathComponent == "profile" }) else { return }
        refreshImage(at: index)
    }

    /// The bars turned light or dark: the same way. The glass bar shows an image that holds both looks always in its light one
    func refreshImages() {
        for index in HotwireTab.all.indices { refreshImage(at: index) }
    }

    private func refreshImage(at index: Int) {
        let strategy = TabIcons.Strategy.current
        let (idle, selected) = images(at: index, strategy: strategy)

        if #available(iOS 18.0, *) {
            guard tabs.indices.contains(index) else { return }
            if strategy == .tintOnly {
                tabs[index].image = idle
            } else if let item = tabs[index].viewController?.tabBarItem {
                item.image = idle
                item.selectedImage = selected ?? idle
            }
        } else if let items = tabBar.items, items.indices.contains(index) {
            items[index].image = idle
            items[index].selectedImage = selected ?? idle
        }
    }

    private func images(at index: Int, strategy: TabIcons.Strategy) -> (idle: UIImage?, selected: UIImage?) {
        let name = HotwireTab.all[index].url.lastPathComponent
        if name == "profile", let profileImages {
            let look = Appearance.shared.bars
            return (LookPicture.of(profileImages.idle, look: look), strategy == .tintOnly ? nil : LookPicture.of(profileImages.selected, look: look))
        }
        return TabIcons.images(tab: name, strategy: strategy, look: Appearance.shared.bars)
    }
}

/// Where the system shows the five tabs. In a wide window of an iPad they float at the top, between the buttons of the
/// navigation bar (iPadOS 18+), else they are the bar at the bottom. It changes while a window is resized
/// (docs/features/mobile-apps/ipad.md)
enum TabsPlace {
    /// Pure: what UIKit goes by
    static func isAtTop(idiom: UIUserInterfaceIdiom, width: UIUserInterfaceSizeClass) -> Bool {
        guard #available(iOS 18.0, *) else { return false }
        return idiom == .pad && width == .regular
    }

    @MainActor static func isAtTop(in controller: UITabBarController) -> Bool {
        isAtTop(idiom: controller.traitCollection.userInterfaceIdiom, width: controller.traitCollection.horizontalSizeClass)
    }

    /// The tabs stand at the top only in a window at least this wide, else at the bottom, so Messages and Notifications stay in
    /// sight with their dots (Jan, 2026-12-31): the system would put what does not fit behind "…" and ">". One width for every
    /// language: from here on all fits in the longest one (a guest's bar in French), and never under 840, so every 11 inch iPad held upright has them at the
    /// bottom. IPadTests fails when a word gets too long for it
    static let topFrom: CGFloat = 912

    /// Pure: a wide window (UIKit would put the tabs at the top) without room for everything
    static func isHeldAtBottom(width: CGFloat, isWide: Bool) -> Bool {
        isWide && width < topFrom
    }
}

/// iOS 26+ (review R1-2): the page scrolls on under the floating Liquid Glass tab bar, as native lists do - the glass
/// shows the content through it instead of a hard edge and an empty band around the capsule. MspWebViewController gives
/// the web view the bar's strip as obscured inset (WebKit's layout viewport ends above the bar, so `position: fixed`
/// elements stay above it) and as scroll inset (the last row scrolls up above the bar); MspWebView keeps the strip out
/// of `env(safe-area-inset-bottom)`. The page sees the same viewport as when it ended above the bar (simulator iOS 26.1
/// and 27.2, native-chrome.md "Night 2026-12-04"). iOS 17-18 keep the page ending at the opaque classic bar.
///
/// On an iPad the bar may stand at the top (TabsPlace): it covers nothing at the bottom then.
enum GlassTabBar {
    static var extendedEdges: UIRectEdge {
        if #available(iOS 26.0, *) { return .bottom }
        return []
    }

    /// The part of a screen the bar covers (MspWebViewController): from the bar's top edge to the screen's bottom, never
    /// more than the bar itself. A bar not laid out yet (frame `.zero`: top 0, height 0) or a screen without a size covers
    /// nothing - else the whole page would sit behind the obscured inset until the next layout pass
    static func overlap(barTop: CGFloat, barHeight: CGFloat, viewHeight: CGFloat) -> CGFloat {
        guard barHeight > 0, viewHeight > 0 else { return 0 }
        return min(max(0, viewHeight - barTop), barHeight).rounded()
    }

    /// The bottom safe area the page sees: what the bar does not already cover
    static func safeAreaBottom(reported: CGFloat, obscured: CGFloat) -> CGFloat {
        max(0, reported - obscured)
    }
}

/// The app's web view (AppDelegate `makeCustomWebView`). Under the glass tab bar (iOS 26+, MspWebViewController) the
/// bar's strip is an obscured inset, but WebKit 26.x still counts it in `env(safe-area-inset-bottom)` (iOS 26.1: 83 px
/// on top of a viewport that already ends above the bar; 27.2 does not): the safe area reported to WebKit leaves the
/// obscured part out, so a page padding with env() gets the home-indicator gap it had before, never the bar twice. The
/// top inset under the glass top bar likewise (GlassTopBar).
final class MspWebView: WKWebView {
    /// WebKit holds its navigation delegate weakly: the proxy in front of Hotwire's lives as long as it is set
    private var navigationProxy: NavigationDelegateProxy?

    /// The web content process ended and nothing was loaded since: a white page (WebProcessWatch.swift EndedPage)
    private(set) var hasEnded = false

    private var endedPageLoop = EndedPageLoop()

    /// No page here can answer a tap on a bar button: its process ended and the next page has not connected yet
    /// (NavButtonComponent keeps the tap until then). A reload of a living page is no such time: it still answers.
    private(set) var awaitsPage = false

    func pageAnswers() {
        awaitsPage = false
    }

    let answerClock = AnswerClock()

    /// An iPad's only (TopStrip.swift), from the first window on
    private(set) var topStrip: TopStrip?

    /// The bar covers more or less of the page than before: the iPad was turned with a window open
    @available(iOS 26.0, *)
    func moveTopStrip() {
        topStrip?.reach(down: obscuredContentInsets.top)
        (window?.rootViewController as? RootController)?.fitClock()
    }

    /// This page comes to the front or leaves it: a tab's other page may have a strip of another colour, or none
    override func willMove(toWindow newWindow: UIWindow?) {
        super.willMove(toWindow: newWindow)
        let root = (newWindow ?? window)?.rootViewController as? RootController
        // Once the tab or the screen has changed
        DispatchQueue.main.async { root?.fitClock() }
    }

    /// A sheet's page has no strip: it begins under its bar
    func wearTopStrip(_ said: String) {
        guard #available(iOS 26.0, *), topStrip != nil || TopStrip.colour(of: said) != nil else { return }
        let strip = topStrip ?? TopStrip()
        if topStrip == nil {
            addSubview(strip)
            topStrip = strip
        }
        strip.reach(down: obscuredContentInsets.top)
        strip.wear(said)
        (window?.rootViewController as? RootController)?.fitClock()
    }

    /// Where the page was touched last, and when (seconds since the start of the device): the share sheet of an iPad comes from
    /// there (SharePopover)
    private(set) var lastTouch: (point: CGPoint, at: TimeInterval)?

    override func hitTest(_ point: CGPoint, with event: UIEvent?) -> UIView? {
        let view = super.hitTest(point, with: event)
        // Not a pointer that only passes over the page
        if view != nil, let event, event.type == .touches { lastTouch = (point, event.timestamp) }
        return view
    }

    @discardableResult
    override func load(_ request: URLRequest) -> WKNavigation? {
        hasEnded = false
        wearTopStrip("")
        let navigation = super.load(LoadLimit.limited(request))
        // Only where somebody takes the failure (Hotwire's cold boot). Its session's delegate does not: a new window's address
        // loaded over the page in use is cancelled there, and giving up later would stop that page's own requests.
        if navigationProxy?.target?.responds(to: #selector(WKNavigationDelegate.webView(_:didFailProvisionalNavigation:withError:))) == true {
            answerClock.start { [weak self] in self?.giveUp(navigation) }
        }
        return navigation
    }

    /// Nothing answered: fails as the request's own timeout would
    private func giveUp(_ navigation: WKNavigation?) {
        guard let hotwire = navigationDelegate else { return }
        hotwire.webView?(self, didFailProvisionalNavigation: navigation, withError: URLError(.timedOut))
        // Unless that started the next load already
        if !answerClock.isRunning { super.stopLoading() }
    }

    override func stopLoading() {
        answerClock.stop()
        super.stopLoading()
    }

    @discardableResult
    override func loadHTMLString(_ string: String, baseURL: URL?) -> WKNavigation? {
        hasEnded = false
        answerClock.stop()
        return super.loadHTMLString(string, baseURL: baseURL)
    }

    /// Hotwire's delegate behind a proxy that reports the web content process terminating (WebProcessWatch.swift);
    /// read back, it is Hotwire's own delegate again
    override var navigationDelegate: WKNavigationDelegate? {
        get { navigationProxy?.target }
        set {
            // Hotwire changes it when a load starts, is done or failed
            answerClock.stop()
            guard let newValue else {
                navigationProxy = nil
                super.navigationDelegate = nil
                return
            }
            let onAnswer: (NavigationDelegateProxy.Answer) -> Void = { [weak self] answer in
                MainActor.assumeIsolated {
                    answer == .redirect ? self?.answerClock.answeredWithARedirect() : self?.answerClock.stop()
                }
            }
            let proxy = NavigationDelegateProxy(target: newValue, onAnswer: onAnswer) { webView in
                // WebKit calls its navigation delegate on the main thread
                MainActor.assumeIsolated { (webView as? MspWebView)?.processEnded() ?? true }
            }
            navigationProxy = proxy
            super.navigationDelegate = proxy
        }
    }

    /// The web content process ended: reported, then who brings the page back - true: Hotwire (EndedPage.Recovery)
    private func processEnded() -> Bool {
        hasEnded = true
        wearTopStrip("")
        awaitsPage = true
        let appState = UIApplication.shared.applicationState
        CrashReporting.webContentProcessTerminated(url: url, inFront: WebProcessWatch.isInFront(inWindow: window != nil, appState: appState))

        let page = RevealedPage.session(of: self)?.activeVisitable as? MspWebViewController
        let inFront = page?.isInFront == true
        let endsAgainAndAgain = inFront && appState != .background && endedPageLoop.ended(path: url?.path ?? "-", now: Date())
        switch EndedPage.recovery(inBackground: appState == .background, inWindow: window != nil, inFront: inFront, endsAgainAndAgain: endsAgainAndAgain) {
        case .hotwire:
            return true
        case .whenShown:
            return false
        case .errorScreen:
            endedPageLoop.startAgain()
            page?.showEndedAgain()
            return false
        }
    }

    /// The one WebKit talks to (the proxy), where `navigationDelegate` answers Hotwire's
    var webKitsNavigationDelegate: WKNavigationDelegate? { super.navigationDelegate }

    override var safeAreaInsets: UIEdgeInsets {
        var insets = super.safeAreaInsets
        if #available(iOS 26.0, *) {
            insets.bottom = GlassTabBar.safeAreaBottom(reported: insets.bottom, obscured: obscuredContentInsets.bottom)
            // The same for the glass top bar (GlassTopBar): 26.1 counts it in `env(safe-area-inset-top)` too
            insets.top = GlassTopBar.safeAreaTop(reported: insets.top, obscured: obscuredContentInsets.top)
        }
        return insets
    }
}
