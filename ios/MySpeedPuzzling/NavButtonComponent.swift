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

    private var added: [UIBarButtonItem] = []
    private var addedTitleView: UIView?
    /// The buttons that carry a badge, by id
    private var badged: [String: (item: UIBarButtonItem, button: Button)] = [:]
    private var badgeObserver: NSObjectProtocol?

    deinit {
        if let badgeObserver {
            NotificationCenter.default.removeObserver(badgeObserver)
        }
    }

    override func onReceive(message: Message) {
        if message.event == "badges", let data: BadgesData = message.data() {
            Task { @MainActor in
                NavBadgeStore.shared.update(Dictionary(data.badges.map { ($0.id, $0.badge) }, uniquingKeysWith: { _, last in last }))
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

        item.leftBarButtonItems = (item.leftBarButtonItems ?? []).filter { !added.contains($0) }
        item.rightBarButtonItems = (item.rightBarButtonItems ?? []).filter { !added.contains($0) }
        if let addedTitleView, item.titleView === addedTitleView {
            item.titleView = nil
        }
        addedTitleView = nil

        // The page's counts first, so the new items (and every other tab's) draw them
        badged = [:]
        let counts = data.buttons.compactMap { button in button.badge.map { (button.id, $0) } }
        NavBadgeStore.shared.update(Dictionary(counts, uniquingKeysWith: { _, last in last }))

        let layout = data.layout ?? "standard"

        // The logo only on a tab's first screen: a pushed one keeps Back (a tab-root page can be pushed - the Puzzles
        // list from Home, the Search quick action)
        let atTabRoot = viewController.navigationController?.viewControllers.first === viewController
        var left = data.buttons.filter { $0.side == "left" && ($0.style != "logo" || atTabRoot) }.map(barItem)

        // A large title on the left (the bar's own large titles do not show above a WebView laid out under the bar):
        // the page's title as the leading item, nothing in the middle
        if layout == "large-title" {
            let label = UILabel()
            label.text = data.title ?? viewController.title ?? item.title
            label.font = .systemFont(ofSize: 26, weight: .bold)
            label.textColor = .label
            label.accessibilityTraits = .header
            left.insert(UIBarButtonItem(customView: label), at: 0)
            let empty = UIView()
            item.titleView = empty
            addedTitleView = empty
        }

        // No title text: an empty middle that still names the screen for VoiceOver
        if layout == "no-title" {
            let middle = UIView(frame: CGRect(x: 0, y: 0, width: 1, height: 1))
            middle.isAccessibilityElement = true
            middle.accessibilityLabel = data.title ?? viewController.title ?? item.title
            middle.accessibilityTraits = .header
            item.titleView = middle
            addedTitleView = middle
        }

        // UIKit lays rightBarButtonItems out from the right edge: the page's last button sits at the far right
        let right = Array(data.buttons.filter { $0.side == "right" }.map(barItem).reversed())
        added = left + right
        observeBadges()

        if let search = data.buttons.first(where: { $0.side == "center" }) {
            let field = SearchFieldButton(placeholder: data.searchPlaceholder ?? search.title) { [weak self] in
                self?.tapped(search.id)
            }
            item.titleView = field
            addedTitleView = field
        }

        guard !added.isEmpty else { return }

        item.leftItemsSupplementBackButton = true
        item.leftBarButtonItems = (item.leftBarButtonItems ?? []) + left
        item.rightBarButtonItems = (item.rightBarButtonItems ?? []) + right
    }

    @MainActor private func barItem(_ button: Button) -> UIBarButtonItem {
        if button.style == "logo", let logo = UIImage(named: "BarLogo") {
            let logoButton = UIButton(type: .custom)
            logoButton.setImage(logo.withRenderingMode(.alwaysOriginal), for: .normal)
            logoButton.translatesAutoresizingMaskIntoConstraints = false
            logoButton.widthAnchor.constraint(equalToConstant: 32).isActive = true
            logoButton.heightAnchor.constraint(equalToConstant: 28).isActive = true
            logoButton.accessibilityLabel = button.title
            LargeContent.enable(on: logoButton, title: button.title, image: logo)
            logoButton.addAction(UIAction { [weak self] _ in self?.tapped(button) }, for: .touchUpInside)
            return UIBarButtonItem(customView: logoButton)
        }

        if button.style == "avatar", button.imageUrl != nil || button.initials != nil {
            let avatar = AvatarButton(imageURL: button.imageUrl, initials: button.initials ?? "?") { [weak self] in
                self?.tapped(button)
            }
            avatar.accessibilityLabel = button.title
            LargeContent.enable(on: avatar, title: button.title, image: nil)
            return UIBarButtonItem(customView: avatar)
        }

        let action = UIAction { [weak self] _ in
            self?.tapped(button)
        }

        let barItem: UIBarButtonItem
        if button.badge != nil, let name = button.iosImage, let image = UIImage(systemName: name) {
            barItem = .badgeable(image: image, title: button.title, action: action)
            badged[button.id] = (barItem, button)
            barItem.showBadge(count: NavBadgeStore.shared.counts[button.id] ?? 0, title: button.title, template: button.badgeLabel)
            return barItem
        } else if let name = button.iosImage, let image = UIImage(systemName: name) {
            barItem = UIBarButtonItem(image: image, primaryAction: action)
        } else {
            barItem = UIBarButtonItem(title: button.title, primaryAction: action)
        }
        barItem.accessibilityLabel = button.title

        return barItem
    }

    /// Another page (or tab) reported new counts: redraw this bar's badges in place
    @MainActor private func observeBadges() {
        guard badgeObserver == nil else { return }
        badgeObserver = NotificationCenter.default.addObserver(forName: NavBadgeStore.didChange, object: nil, queue: .main) { [weak self] _ in
            MainActor.assumeIsolated { self?.showBadges() }
        }
    }

    @MainActor private func showBadges() {
        for (id, entry) in badged {
            entry.item.showBadge(count: NavBadgeStore.shared.counts[id] ?? 0, title: entry.button.title, template: entry.button.badgeLabel)
        }
    }

    /// A button naming a tab switches to it natively (the logo → Home); every other one the page handles
    @MainActor private func tapped(_ button: Button) {
        if let tab = button.tab, let controller = (delegate?.destination as? UIViewController)?.tabBarController as? HotwireTabBarController {
            // The logo on Home's own first screen: back to the top (R1-14); else Home's first screen
            let active = controller.activeNavigator
            if HotwireTab.all.first(where: { controller.navigator(for: $0) === active })?.url.lastPathComponent == tab,
               active.rootViewController.viewControllers.count == 1 {
                controller.scrollToTopIfAtRoot(active)
                return
            }
            controller.selectTab(named: tab)
            return
        }
        tapped(button.id)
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
    }

    struct BadgesData: Decodable {
        let badges: [Badge]
    }

    struct Badge: Decodable {
        let id: String
        let badge: Int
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

        setImage(Self.initialsImage(initials), for: .normal)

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
            Brand.primaryUIColor.setFill()
            UIBezierPath(ovalIn: CGRect(x: 0, y: 0, width: size, height: size)).fill()
            let text = NSAttributedString(string: String(initials.prefix(1)), attributes: [
                .font: UIFont.systemFont(ofSize: 15, weight: .semibold),
                .foregroundColor: UIColor.white,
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
