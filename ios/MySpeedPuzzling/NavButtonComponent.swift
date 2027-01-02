import HotwireNative
import UIKit

/// The page's native top bar (docs/features/mobile-apps/native-chrome.md "Top bar", web:
/// native_nav_buttons_controller.js): `connect` brings the layout and the buttons (id, title, side, style, SF Symbol,
/// the avatar's picture); a tap replies with the button's id and the page clicks its own element. Every page sends a
/// list, an empty one too, so a screen never keeps an older page's buttons. Only what this component added is ever
/// removed - the Done button of a modal and the Back button stay (`leftItemsSupplementBackButton`).
///
/// Layouts: `no-title` (the top bar of shells advertising `top-bar`, TopBar.swift: no title text - the page's <h1> is
/// the title; the middle keeps the page title for VoiceOver), `standard` (avatar left, title in the middle, actions
/// right), `search` (a search field fills the middle), `large-title` (a large title, every action right with the avatar
/// last). The server picks one. A button with `tab` switches to that tab itself; style `logo` is the bundled logo.
/// A button with `badge` (shells advertising `nav-badges`, NavBadges.swift) shows its unread count; `badges` brings new
/// counts while the page is open, and every tab's bar follows them (NavBadgeStore).
final class NavButtonComponent: BridgeComponent {
    override class var name: String { "button" }

    /// What this component put into the bar (or adopted from NavBarPrefill)
    private var shown: NavBarItems?
    private var badgeObserver: NSObjectProtocol?
    /// A button tapped while there was no page to answer: iOS had ended it and the next one was not there yet
    private var waitingTap: WaitingTap?

    /// Opens what was tapped once the page can answer - while the player still waits for it, and only when the page has
    /// that button (also a pre-filled one, NavBarPrefill)
    struct WaitingTap {
        static let patience: TimeInterval = 30
        let id: String
        let at: Date
        /// Where it was tapped: its screen may have left the stack by the time the page answers
        weak var stack: UINavigationController?

        func replays(now: Date, inFront: Bool, buttons: [Button]) -> Bool {
            inFront && now.timeIntervalSince(at) <= Self.patience && buttons.contains { $0.id == id }
        }
    }

    /// A kept tap whose page was gone before it could answer: a redirected address is replaced by a second screen right
    /// after the first one connects (RedirectAfterTransition) - that one makes the tap
    struct PassedOnTap {
        static let patience: TimeInterval = 3
        let tap: WaitingTap
        let at: Date

        func takes(_ other: UINavigationController?, now: Date) -> Bool {
            tap.stack != nil && tap.stack === other && !isOver(now: now)
        }

        func isOver(now: Date) -> Bool {
            now.timeIntervalSince(at) > Self.patience
        }
    }

    @MainActor private static var passedOn: PassedOnTap?

    deinit {
        if let badgeObserver {
            NotificationCenter.default.removeObserver(badgeObserver)
        }
    }

    override func onReceive(message: Message) {
        if message.event == "badges", let data: BadgesData = message.data() {
            Task { @MainActor in
                // A page the app loaded in a hidden tab by itself may be from before a sign-in / sign-out (TabStartOver)
                guard TabStartOver.reportCounts(self.delegate?.destination as? UIViewController) else { return }
                NavBadgeStore.shared.update(
                    Dictionary(data.badges.map { ($0.id, $0.badge) }, uniquingKeysWith: { _, last in last }),
                    dots: Dictionary(data.badges.compactMap { badge in badge.dot.map { (badge.id, $0) } }, uniquingKeysWith: { _, last in last })
                )
            }
            return
        }

        guard message.event == "connect", let data: ConnectData = message.data() else { return }

        Task { @MainActor in
            self.show(data)
        }
    }

    @MainActor private func show(_ data: ConnectData) {
        guard let viewController = delegate?.destination as? UIViewController else { return }
        let item = viewController.navigationItem

        // The page's counts first, so the items (and every other tab's) draw them
        let counts = data.buttons.compactMap { button in button.badge.map { (button.id, $0) } }
        // Not from a page the app loaded in a hidden tab by itself: maybe the old account's counts (TabStartOver)
        let dots = data.buttons.compactMap { button in button.dot.map { (button.id, $0) } }
        if TabStartOver.reportCounts(viewController) {
            NavBadgeStore.shared.update(Dictionary(counts, uniquingKeysWith: { _, last in last }), dots: Dictionary(dots, uniquingKeysWith: { _, last in last }))
        }
        NavBarPrefill.remember(data, from: viewController)

        let atTabRoot = viewController.navigationController?.viewControllers.first === viewController
        let inAdd = SideMenu.shared?.isAdd(viewController.navigationController) == true
        let visible = NavBarPrefill.visibleButtons(data.buttons, atTabRoot: atTabRoot, inAdd: inAdd)
        let title = data.title ?? viewController.title ?? item.title
        SideMenu.shared?.bar(of: viewController, showsMenu: visible.contains(where: \.opensSideMenu))

        // The page answers from here on: a tap made while there was none (its process had ended) is made now
        let page = viewController as? MspWebViewController
        (page?.visitableView.webView as? MspWebView)?.pageAnswers()
        var waiting = waitingTap
        waitingTap = nil
        defer {
            if let waiting {
                if viewController.navigationController == nil {
                    Self.passedOn = PassedOnTap(tap: waiting, at: Date())
                } else if waiting.replays(now: Date(), inFront: page?.isInFront == true, buttons: visible) {
                    make(waiting)
                }
            }
        }

        // The items put in ahead of the page (NavBarPrefill) become this component's
        if shown == nil, let prefilled = (viewController as? MspWebViewController)?.takeNavBarPrefill() {
            shown = prefilled
            waiting = prefilled.waitingTap ?? waiting
            prefilled.waitingTap = nil
        }

        if let passed = Self.passedOn {
            if passed.takes(viewController.navigationController, now: Date()) {
                waiting = waiting ?? passed.tap
                Self.passedOn = nil
            } else if passed.isOver(now: Date()) {
                Self.passedOn = nil
            }
        }

        // The bar shows these buttons already (a pre-fill, or the page connecting again on Back): keep every item - no
        // redraw, no blink - and only take the new labels and counts
        if let shown, NavBarPrefill.sameBar(shown: shown.data, incoming: data, atTabRoot: atTabRoot, inAdd: inAdd) {
            shown.adopt(data, visible: visible, title: title)
            shown.onTap = { [weak self] button in self?.tapped(button) }
            shown.showBadges()
            observeBadges()
            return
        }

        shown?.remove(from: item)
        shown = nil

        let items = NavBarItems(data: ConnectData(layout: data.layout, title: data.title, searchPlaceholder: data.searchPlaceholder, buttons: visible), title: title)
        items.onTap = { [weak self] button in self?.tapped(button) }
        shown = items
        observeBadges()
        items.install(on: item)
        BarMiddlePlace.settle(on: viewController)
    }

    /// Another page (or tab) reported new counts: redraw this bar's badges in place
    @MainActor private func observeBadges() {
        guard badgeObserver == nil else { return }
        badgeObserver = NotificationCenter.default.addObserver(forName: NavBadgeStore.didChange, object: nil, queue: .main) { [weak self] _ in
            MainActor.assumeIsolated { self?.shown?.showBadges() }
        }
    }

    /// A button naming a tab switches to it natively (the logo → Home); every other one the page handles
    @MainActor private func tapped(_ button: Button) {
        if button.opensSideMenu {
            SideMenu.shared?.open()
            return
        }
        if let tab = button.tab, let viewController = delegate?.destination as? UIViewController {
            NavBarItems.switchTab(tab, from: viewController)
            return
        }
        if let page = delegate?.destination as? MspWebViewController, (page.visitableView.webView as? MspWebView)?.awaitsPage == true {
            waitingTap = WaitingTap(id: button.id, at: Date(), stack: page.navigationController)
            return
        }
        tapped(button.id)
    }

    @MainActor private func make(_ tap: WaitingTap) {
        Task { @MainActor in
            let made = (try? await reply(to: "connect", with: Tap(id: tap.id))) ?? false
            if !made {
                Self.passedOn = PassedOnTap(tap: tap, at: Date())
            }
        }
    }

    private func tapped(_ id: String) {
        Task {
            try? await reply(to: "connect", with: Tap(id: id))
        }
    }

    struct ConnectData: Decodable {
        let layout: String?
        let title: String?
        let searchPlaceholder: String?
        let buttons: [Button]
    }

    struct Button: Decodable {
        let id: String
        let title: String
        let side: String
        let style: String?
        let iosImage: String?
        let imageUrl: String?
        let initials: String?
        let tab: String?
        /// The unread count (0 = none) of a button that can carry a badge; null for the others
        let badge: Int?
        /// The spoken label with a badge, `%count%` = the badge text
        let badgeLabel: String?
        /// A dot without a number while the count is 0 (Notifications: new finishes of followed puzzlers only); servers
        /// before 2026-12-19 send none
        var dot: Bool? = nil
        /// The spoken label with the dot
        var dotLabel: String? = nil

        /// The ☰ of the menu under the card (SideMenu): the app opens it itself, the page hears of no tap
        var opensSideMenu: Bool { style == "side-menu" }
    }

    struct BadgesData: Decodable {
        let badges: [Badge]
    }

    struct Badge: Decodable {
        let id: String
        let badge: Int
        /// See Button.dot; null = keep the dot the store has
        var dot: Bool? = nil
    }

    struct Tap: Encodable {
        let id: String
    }
}

/// The signed-in player's picture in the bar: loaded once per URL (cached for the process), the initial on the brand
/// colour until then or without a picture. Only pictures of the app's own site or its image host are loaded.
final class AvatarButton: UIButton {
    private static let cache = NSCache<NSString, UIImage>()
    private static let size: CGFloat = 32

    private let onTap: () -> Void

    init(imageURL: String?, initials: String, onTap: @escaping () -> Void) {
        self.onTap = onTap
        super.init(frame: CGRect(x: 0, y: 0, width: Self.size, height: Self.size))

        translatesAutoresizingMaskIntoConstraints = false
        widthAnchor.constraint(equalToConstant: Self.size).isActive = true
        heightAnchor.constraint(equalToConstant: Self.size).isActive = true
        layer.cornerRadius = Self.size / 2
        clipsToBounds = true
        imageView?.contentMode = .scaleAspectFill
        addAction(UIAction { [weak self] _ in self?.onTap() }, for: .touchUpInside)

        setImage(LookPicture.draw { Self.initialsImage(initials) }, for: .normal)

        guard let imageURL, let url = URL(string: imageURL), Self.isOwnHost(url) else { return }

        if let cached = Self.cache.object(forKey: imageURL as NSString) {
            setImage(cached, for: .normal)
            return
        }

        Task { [weak self] in
            var request = URLRequest(url: url, timeoutInterval: 15)
            request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")
            guard let (data, _) = try? await URLSession.shared.data(for: request), let image = UIImage(data: data) else { return }
            Self.cache.setObject(image, forKey: imageURL as NSString)
            await MainActor.run { self?.setImage(image, for: .normal) }
        }
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        fatalError("init(coder:) has not been implemented")
    }

    static func isOwnHost(_ url: URL) -> Bool {
        guard let host = url.host, let ownHost = Environment.baseURL.host, ["https", "http"].contains(url.scheme) else { return false }
        let site = ownHost.split(separator: ".").suffix(2).joined(separator: ".")
        return host == ownHost || host == site || host.hasSuffix("." + site)
    }

    private static func initialsImage(_ initials: String) -> UIImage {
        UIGraphicsImageRenderer(size: CGSize(width: size, height: size)).image { _ in
            Palette.coral.setFill()
            UIBezierPath(ovalIn: CGRect(x: 0, y: 0, width: size, height: size)).fill()
            let text = NSAttributedString(string: String(initials.prefix(1)), attributes: [
                .font: UIFont.systemFont(ofSize: 15, weight: .semibold),
                .foregroundColor: Palette.onCoral,
            ])
            let textSize = text.size()
            text.draw(at: CGPoint(x: (size - textSize.width) / 2, y: (size - textSize.height) / 2))
        }
    }
}

/// The search field filling the middle of the bar (layout `search`): it looks like a field and opens the site's own
/// search bar when tapped.
final class SearchFieldButton: UIButton {
    private let onTap: () -> Void

    init(placeholder: String, onTap: @escaping () -> Void) {
        self.onTap = onTap
        super.init(frame: CGRect(x: 0, y: 0, width: 600, height: 36))

        var configuration = UIButton.Configuration.filled()
        configuration.baseBackgroundColor = .secondarySystemFill
        configuration.baseForegroundColor = .secondaryLabel
        configuration.cornerStyle = .capsule
        configuration.image = UIImage(systemName: "magnifyingglass")
        configuration.imagePadding = 6
        configuration.title = placeholder
        configuration.titleLineBreakMode = .byTruncatingTail
        self.configuration = configuration
        contentHorizontalAlignment = .leading

        translatesAutoresizingMaskIntoConstraints = false
        heightAnchor.constraint(equalToConstant: 36).isActive = true
        let wide = widthAnchor.constraint(equalToConstant: 600)
        wide.priority = .defaultLow
        wide.isActive = true

        accessibilityLabel = placeholder
        addAction(UIAction { [weak self] _ in self?.onTap() }, for: .touchUpInside)
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        fatalError("init(coder:) has not been implemented")
    }

    override var intrinsicContentSize: CGSize {
        CGSize(width: UIView.layoutFittingExpandedSize.width, height: 36)
    }
}

/// The Large Content Viewer for the bar's custom views (review R1-15): at the accessibility text sizes a long press on a
/// system bar button shows its icon and title large in the middle of the screen; custom views (the logo, the player's
/// picture, the badged buttons before iOS 26) need it switched on. `image` nil = the button's current image.
enum LargeContent {
    @MainActor static func enable(on button: UIButton, title: String, image: UIImage?) {
        button.showsLargeContentViewer = true
        button.largeContentTitle = title
        button.largeContentImage = image
        button.scalesLargeContentImage = true
        button.addInteraction(UILargeContentViewerInteraction())
    }
}
