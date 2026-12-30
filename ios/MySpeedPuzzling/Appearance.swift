import HotwireNative
import UIKit
import WebKit

/// Bridge component "appearance" (docs/features/mobile-apps/dark-mode.md): every page tells the shell the look chosen on this
/// phone (`setting`) and whether the page itself stays light (`page`). Registered only with `MSP_DARK_LOOK`: its name in the
/// user agent is what makes the site dark.
final class AppearanceComponent: BridgeComponent {
    override class var name: String { "appearance" }

    override func onReceive(message: Message) {
        guard message.event == "connect", let data: ConnectData = message.data() else { return }
        Task { @MainActor in
            guard let page = (self.delegate?.destination as? HasPageLook)?.pageLook else { return }
            page.said(Look.said(setting: data.setting, page: data.page))
        }
    }

    struct ConnectData: Decodable {
        let setting: String?
        let page: String?
    }
}

/// Bridge component "appearance-purple": only a name - the dark bars of this version are purple, so the site sends its purple dark
/// look. Without it the page is coral in the dark, as the bars of 1.4.0 are (PlatformDetector::PURPLE_APPEARANCE_COMPONENT)
final class PurpleAppearanceCapability: BridgeComponent {
    override class var name: String { "appearance-purple" }

    override func onReceive(message: Message) {}
}

/// A screen with a page of the site: it has a look of its own
@MainActor
protocol HasPageLook: UIViewController {
    var pageLook: PageLook { get }
}

/// What one screen knows about its page's look, and the look it wears. The screen's own override paints the page, its web view
/// and what lies around it; the bars and everything the system draws follow the window (Appearance)
@MainActor
final class PageLook {
    /// How long a loaded page may stay silent before it is asked: its own message is the usual way and comes at once
    static let wait: TimeInterval = 1.5

    private(set) weak var screen: UIViewController?
    private(set) var page: Look.Page = .loading
    private var heard = false
    private var generation = 0
    /// The look changed while the screen was in no window: its web view still holds the page as it was painted before
    private var turnedUnseen = false

    init(_ screen: UIViewController) {
        self.screen = screen
        // Here, not when the screen's view loads: a tab loaded in the background has none before it is shown, and a choice made
        // meanwhile passed it by
        Appearance.shared.add(screen)
    }

    private var addressIsLight: Bool {
        guard let url = (screen as? Visitable)?.currentVisitableURL else { return false }
        return Hotwire.config.pathConfiguration.properties(for: url)["look"] as? String == "light"
    }

    var look: Look {
        Look.of(page: page, addressIsLight: addressIsLight, remembered: Appearance.shared.setting, phoneIsDark: Appearance.shared.phoneIsDark)
    }

    /// A load began: what was said before stands until the page says it again or is asked
    func loadStarted() {
        generation += 1
        heard = false
        wear()
    }

    func rendered() {
        guard Environment.darkLookEnabled else { return }
        let mine = generation
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.wait) { [weak self] in
            guard let self, self.generation == mine else { return }
            self.ask()
        }
    }

    /// No message from the page: its script comes late, or the message was lost (one whose address the page has changed meanwhile
    /// is dropped). Its HTML knows. A page that is not ours is not asked, and without a usable answer everything stays as it is.
    /// The page's message wins, also over an answer on its way: nothing turns twice
    func ask() {
        guard !heard, let page = pageToAsk(), let url = page.url, LinkMenu.isOwnSite(url, baseURL: Environment.baseURL) else { return }
        let mine = generation
        page.ask { [weak self] answer in
            // The web view goes from screen to screen: by now it may show, and speak for, another page
            guard let self, self.generation == mine, !self.heard, self.pageToAsk()?.url?.path == url.path,
                  let said = Look.answered(answer) else { return }
            self.become(said)
        }
    }

    struct AskedPage {
        let url: URL?
        let ask: @MainActor (@escaping @MainActor (Any?) -> Void) -> Void
    }

    /// Another one in the tests
    lazy var pageToAsk: @MainActor () -> AskedPage? = { [weak self] in
        guard let webView = (self?.screen as? Visitable)?.visitableView.webView else { return nil }
        return AskedPage(url: webView.url) { answer in
            webView.evaluateJavaScript(Look.question) { result, _ in answer(result) }
        }
    }

    /// nil = a message this version cannot read: as if nothing came
    func said(_ page: Look.Page?) {
        guard let page else { return }
        heard = true
        become(page)
    }

    private func become(_ page: Look.Page) {
        self.page = page
        let kept = Look.remember(page: page, addressIsLight: addressIsLight, remembered: Appearance.shared.setting)
        if !Appearance.shared.remember(kept) { wear() }
    }

    /// The choice changed on another page: the site turns this one as well
    fileprivate func follow(_ setting: Look.Setting?) {
        if case .said(_, let staysLight) = page, let setting { page = .said(setting, staysLight: staysLight) }
        wear()
    }

    func wear() {
        guard Environment.darkLookEnabled, let screen else { return }
        if screen.overrideUserInterfaceStyle != look.style {
            screen.overrideUserInterfaceStyle = look.style
            // Hotwire keeps a picture of a page further down the stack and shows it on Back until the page is there again. It
            // cannot turn: without it the screen waits on the ground of the new look
            (screen as? Visitable)?.visitableView.clearScreenshot()
            turnedUnseen = screen.viewIfLoaded?.window == nil
        }
        Appearance.shared.barsFollow()
    }

    /// A tab that comes to the front after the look changed: its web view shows the old picture for a moment, until WebKit has
    /// painted the page anew. The ground of the new look covers it that long
    func coverOldPicture() {
        guard turnedUnseen else { return }
        turnedUnseen = false
        // No web view: this screen is further down a stack, and its page is loaded again anyway
        guard let view = (screen as? Visitable)?.visitableView, let webView = view.webView else { return }
        let cover = UIView(frame: view.bounds)
        cover.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        cover.backgroundColor = Palette.page
        cover.isUserInteractionEnabled = false
        view.addSubview(cover)
        webView.callAsyncJavaScript(
            "await new Promise(painted => requestAnimationFrame(() => requestAnimationFrame(painted)))",
            in: nil, in: .defaultClient
        ) { [weak cover] _ in cover?.removeFromSuperview() }
        // A page that never answers is still a page
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.6) { [weak cover] in cover?.removeFromSuperview() }
    }
}

/// The look of the app around the pages: the bars, alerts, menus, the keyboard. All of it follows the page in front of the
/// tab in front, so the setting is put on the window. A sheet's stack has its own (it does not take over that of the page it came from)
@MainActor
final class Appearance {
    static let shared = Appearance()
    /// For what does not follow the look by itself (TabBarContrast)
    static let barsDidChange = Notification.Name("MspAppearanceBarsDidChange")

    private static let key = "look_setting"
    private let screens = NSHashTable<UIViewController>.weakObjects()
    private weak var window: UIWindow?
    private var pageInFront: () -> UIViewController? = { nil }
    private(set) var setting = UserDefaults.standard.string(forKey: Appearance.key).flatMap(Look.Setting.init(rawValue:))

    /// What the bars wear now; light in a build without the dark look
    private(set) var bars = Look.light

    /// The phone's own look: the scene's, which no override of ours reaches
    var phoneIsDark: Bool { window?.windowScene?.traitCollection.userInterfaceStyle == .dark }

    /// `pageInFront`: the top page of the tab in front, never a sheet's
    func start(in window: UIWindow, pageInFront: @escaping () -> UIViewController?) {
        guard Environment.darkLookEnabled else { return }
        self.window = window
        self.pageInFront = pageInFront
        window.windowScene?.registerForTraitChanges([UITraitUserInterfaceStyle.self]) { [weak self] (_: UIWindowScene, _) in
            // The system turns the scene for its two pictures of the app while it goes to the background
            guard UIApplication.shared.applicationState != .background else { return }
            self?.everybodyFollows()
        }
        // A phone that turned while the app was away: that change was passed over above, and none comes for it later
        for name in [UIScene.willEnterForegroundNotification, UIScene.didActivateNotification] {
            NotificationCenter.default.addObserver(forName: name, object: window.windowScene, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.everybodyFollows() }
            }
        }
        barsFollow()
    }

    func add(_ screen: UIViewController) {
        screens.add(screen)
    }

    /// True when it changed something: every screen has been told then
    fileprivate func remember(_ setting: Look.Setting?) -> Bool {
        guard Environment.darkLookEnabled, setting != self.setting else { return false }
        self.setting = setting
        UserDefaults.standard.set(setting?.rawValue, forKey: Self.key)
        everybodyFollows()
        return true
    }

    func everybodyFollows() {
        for case let screen as HasPageLook in screens.allObjects { screen.pageLook.follow(setting) }
        barsFollow()
    }

    /// Before a page is there: the look its bars will most likely have
    private var expected: Look {
        Look.of(page: .loading, addressIsLight: false, remembered: setting, phoneIsDark: phoneIsDark)
    }

    func barsFollow() {
        guard Environment.darkLookEnabled, let window else { return }
        let front = (pageInFront() as? HasPageLook)?.pageLook.look ?? expected
        bars = front
        if window.overrideUserInterfaceStyle != front.style {
            window.overrideUserInterfaceStyle = front.style
            NotificationCenter.default.post(name: Self.barsDidChange, object: nil)
        }
        for case let screen as HasPageLook in screens.allObjects {
            guard let stack = screen.navigationController, stack.presentingViewController != nil, stack.topViewController === screen else { continue }
            if stack.overrideUserInterfaceStyle != screen.pageLook.look.style { stack.overrideUserInterfaceStyle = screen.pageLook.look.style }
        }
    }
}

extension HotwireWebViewController {
    /// The ground a page is awaited on, instead of the system's white or black. Without the dark look all of it is white anyway
    func paintGround(of webView: WKWebView? = nil) {
        guard Environment.darkLookEnabled else { return }
        // Never loads the view: a sheet's page gets its web view before it is presented, and viewDidLoad asks whether it is
        // a sheet (its ✕). viewDidLoad paints it then
        viewIfLoaded?.backgroundColor = Palette.page
        visitableView.backgroundColor = Palette.page
        // Clear while the page is awaited: nothing white over the ground. Never a colour on its scroll view: WebKit paints that one
        // in the page's own ground, which is grey on Settings, also under the glass bars (`pageCoversGround`)
        webView?.isOpaque = false
        webView?.backgroundColor = Palette.page
    }

    /// The page is there: its own ground reaches under the bars again
    func pageCoversGround() {
        guard Environment.darkLookEnabled else { return }
        visitableView.webView?.isOpaque = true
    }
}

extension Look {
    var style: UIUserInterfaceStyle { self == .dark ? .dark : .light }
}

/// A picture drawn in code from the palette: drawn once for each look, and the view that shows it takes the right one
enum LookPicture {
    static func draw(_ picture: () -> UIImage) -> UIImage {
        guard Environment.darkLookEnabled else {
            var light = UIImage()
            UITraitCollection(userInterfaceStyle: .light).performAsCurrent { light = picture() }
            return light
        }
        return bothLooks(picture)
    }

    /// Registered with its scale: without it the image comes back three times as big, and always in the light look
    static func bothLooks(_ picture: () -> UIImage) -> UIImage {
        let asset = UIImageAsset()
        var light = UITraitCollection(userInterfaceStyle: .light)
        for style in [UIUserInterfaceStyle.dark, .light] {
            let look = UITraitCollection(userInterfaceStyle: style)
            var drawn = UIImage()
            look.performAsCurrent { drawn = picture() }
            let traits = UITraitCollection { mutable in
                mutable.userInterfaceStyle = style
                mutable.displayScale = drawn.scale
            }
            asset.register(drawn, with: traits)
            light = traits
        }
        return asset.image(with: light)
    }

    /// One look of such a picture, alone: for a view that does not choose by itself (the glass tab bar)
    static func of(_ picture: UIImage, look: Look) -> UIImage {
        let traits = UITraitCollection { mutable in
            mutable.userInterfaceStyle = look.style
            mutable.displayScale = picture.scale
        }
        guard Environment.darkLookEnabled, let drawn = picture.imageAsset?.image(with: traits).cgImage else { return picture }
        return UIImage(cgImage: drawn, scale: picture.scale, orientation: .up).withRenderingMode(picture.renderingMode)
    }
}
