import HotwireNative
import UIKit

/// The top bar of Jan's decision (2026-12-02, docs/features/mobile-apps/native-chrome.md "Top bar"): no title text, on
/// the tab roots the logo left (to Home) and Search, Messages, Notifications / Sign in and the menu ☰ right; the
/// player's picture is the Profile tab's icon. The server sends that bar only to shells advertising this name.
/// Handles no message - NavButtonComponent draws the bar, AuthStateComponent brings the picture.
final class TopBarCapability: BridgeComponent {
    override class var name: String { "top-bar" }

    override func onReceive(message: Message) {}
}

/// The top bar's surface (Jan's F3 + F4, 2026-12-05): one look in every state - the page's white, no blur, no hairline.
/// The bar drew no background of its own (only `scrollEdgeAppearance` was set, to the default), so its strip showed the
/// layer behind it, the stack's navigation-controller view (found with a colour probe):
/// - a push or a Back swipe dims that container: a grey band over the whole bar (rgb 207 on Jan's iPhone) until the
///   transition ends. Tab stacks get an opaque white bar (`make`), the same for standard, scroll-edge, compact and
///   compact scroll-edge, so no state and no transition swaps it. Its surface is a white image, not `backgroundColor`:
///   the iOS 26 bar draws any background colour - even `.systemBackground` - a shade darker (rgb 245 next to the page's
///   255), an image as it is. A white container alone is not enough: the transition dims it grey again.
/// - a sheet's container is the sheet's own glass: the page behind it blurred into the strip (F4's pink smear). A sheet
///   keeps a transparent bar (`makeSheet`): its bar is 16 pt taller than the layout counts (the grabber's room, iOS 26
///   sheets), so the page starts under the bar's lower part and an opaque bar hid that strip - the menu's player card
///   lost its top edge. A white backdrop (`applySheet`) fills the sheet's top down to the page instead, above the
///   stack's transition view so a push inside the sheet (the sign-in funnel) never dims it grey, and the container is
///   white too.
/// The Liquid Glass buttons, the close (✕) and the system's soft edge over content scrolled up to the bar stay as they
/// were. Unit-tested (NavBarPrefillTests).
/// Since F14 (2026-12-05) a tab's web screens on iOS 26+ set the system's Liquid Glass bar on their item over this one
/// and run under it (GlassTopBar.swift); the white bar stays for iOS 17-18 and every other bar (the search screen).
/// Sheets keep `makeSheet` / `applySheet` on every iOS.
enum TopBarAppearance {
    /// The page's background: Bootstrap's body white (the app is light only - UIUserInterfaceStyle)
    static let surface = UIGraphicsImageRenderer(size: CGSize(width: 1, height: 1)).image { context in
        UIColor.white.setFill()
        context.fill(CGRect(x: 0, y: 0, width: 1, height: 1))
    }

    static func make() -> UINavigationBarAppearance {
        let appearance = UINavigationBarAppearance()
        appearance.configureWithTransparentBackground()
        appearance.backgroundImage = surface
        appearance.backgroundImageContentMode = .scaleToFill
        // No hairline: the page starts below the bar
        appearance.shadowColor = .clear
        appearance.shadowImage = nil
        return appearance
    }

    /// A sheet's bar: no surface of its own, the sheet's white container shows through
    static func makeSheet() -> UINavigationBarAppearance {
        let appearance = UINavigationBarAppearance()
        appearance.configureWithTransparentBackground()
        appearance.shadowColor = .clear
        return appearance
    }

    /// MspWebViewController.viewWillAppear / viewDidLayoutSubviews, every screen of a presented stack (the menu, the
    /// sign-in funnel, any modal): the transparent bar, and a white backdrop from the sheet's top edge down to where the
    /// screen's view begins - above the stack's transition view, below the bar, so a push inside the sheet never dims it
    @MainActor static func applySheet(to viewController: UIViewController) {
        guard let stack = viewController.navigationController else { return }
        stack.view.backgroundColor = .white

        let item = viewController.navigationItem
        if item.standardAppearance == nil {
            let appearance = makeSheet()
            item.standardAppearance = appearance
            item.scrollEdgeAppearance = appearance
            item.compactAppearance = appearance
            item.compactScrollEdgeAppearance = appearance
        }

        let backdrop = stack.view.subviews.first { $0 is SheetBarBackdrop } ?? {
            let view = SheetBarBackdrop()
            stack.view.insertSubview(view, belowSubview: stack.navigationBar)
            return view
        }()
        let top = viewController.view.convert(CGPoint.zero, to: stack.view).y
        backdrop.frame = CGRect(x: 0, y: 0, width: stack.view.bounds.width, height: max(0, top))
    }

    /// The white behind a sheet's bar (applySheet)
    final class SheetBarBackdrop: UIView {
        override init(frame: CGRect) {
            super.init(frame: frame)
            backgroundColor = .white
            isUserInteractionEnabled = false
            autoresizingMask = [.flexibleWidth]
        }

        @available(*, unavailable)
        required init?(coder: NSCoder) {
            fatalError("init(coder:) has not been implemented")
        }
    }

    /// AppDelegate, before the first bar exists: every navigation bar of the app (a sheet's screens override it -
    /// `applySheet`)
    @MainActor static func apply(to bar: UINavigationBar? = nil) {
        let bar = bar ?? .appearance()
        let appearance = make()
        bar.standardAppearance = appearance
        bar.scrollEdgeAppearance = appearance
        bar.compactAppearance = appearance
        bar.compactScrollEdgeAppearance = appearance
    }
}

extension HotwireTabBarController {
    /// Selects a tab by its name (`home`, `puzzles`, ...) back on its first screen: the top bar's logo goes to the Hub
    func selectTab(named name: String) {
        guard let index = HotwireTab.all.firstIndex(where: { $0.url.lastPathComponent == name }) else { return }

        if #available(iOS 18.0, *), tabs.indices.contains(index) {
            selectedTab = tabs[index]
        } else {
            selectedIndex = index
        }
        navigator(for: HotwireTab.all[index])?.rootViewController.popToRootViewController(animated: true)
        // A tab shown this way is shown like a tap on the bar (ConnectionReturn: "No connection" tries again)
        DispatchQueue.main.async { [weak self] in (self as? MspTabBarController)?.onTabShown?() }
    }
}

/// The Profile tab's icon: the signed-in player's picture (round, cached), the initial on the brand colour until it
/// loads or without a picture, with a ring in the selected colour when the tab is selected; a guest gets the person
/// glyph (TabBar.swift). MspTabBarController.refreshProfileImage puts them into the bar.
@MainActor
enum ProfileTabAvatar {
    private static let cache = NSCache<NSString, UIImage>()
    private static var shown: String?
    /// A failed download of the shown key's picture: tried again by a later auth-state report (every page sends one),
    /// not before this time; the wait doubles after each failure (1 min … 16 min) so a dead image host is not hammered
    private static var retry: (at: Date, delay: TimeInterval)?

    /// The picture's diameter as the research drew it (proposal C), and the ring outside it: a 1.5 pt gap, a 1.5 pt line
    /// (26 pt - about the glyphs' optical size)
    static let size: CGFloat = 26
    static let ringGap: CGFloat = 1.5
    static let ringWidth: CGFloat = 1.5
    /// Both states share one canvas, so the picture does not move when the ring appears
    static var canvas: CGFloat { size + 2 * (ringGap + ringWidth) }
    /// Empty space under the picture: the bar centres every image, so the ring ends where the glyphs end (their images
    /// are 26.25 pt and end at the glyph - tools/store-assets/tabs/build_tab_icons.py) - one icon -> label gap for all
    /// five tabs (Jan 2026-12-03)
    static let glyphImageHeight: CGFloat = 26.25
    static var liftBelow: CGFloat { canvas - glyphImageHeight }

    /// A new scene has a new tab bar: the picture is set again by the next auth-state report
    static func forget() {
        shown = nil
        retry = nil
    }

    /// Pure (TabBarTests): the next wait after a failure - 1 minute, then doubled, at most 16 minutes
    static func nextRetryDelay(after previous: TimeInterval?) -> TimeInterval {
        min((previous ?? 30) * 2, 16 * 60)
    }

    static func apply(signedIn: Bool, avatarURL: String?, initials: String?, to controller: MspTabBarController, now: Date = Date()) {
        let key = signedIn ? "\(avatarURL ?? "")|\(initials ?? "")" : "guest"
        let isRetry = key == shown && retry.map { now >= $0.at } == true
        guard key != shown || isRetry else { return }

        if !isRetry {
            shown = key
            retry = nil

            guard signedIn else {
                controller.profileImages = nil
                return
            }

            controller.profileImages = states(of: round(initialsImage(initials ?? "?")))
        }

        guard let avatarURL, let url = URL(string: avatarURL), AvatarButton.isOwnHost(url) else { return }

        if let cached = cache.object(forKey: avatarURL as NSString) {
            controller.profileImages = states(of: cached)
            return
        }

        // Until this attempt ends, no report starts another one
        let delay = nextRetryDelay(after: retry?.delay)
        retry = (.distantFuture, retry?.delay ?? 30)

        Task {
            var request = URLRequest(url: url, timeoutInterval: 15)
            request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")
            let loaded = try? await URLSession.shared.data(for: request)
            // Only if the player has not changed meanwhile
            guard shown == key else { return }
            guard let data = loaded?.0, let image = UIImage(data: data) else {
                retry = (Date().addingTimeInterval(delay), delay)
                return
            }
            let rounded = round(image)
            cache.setObject(rounded, forKey: avatarURL as NSString)
            retry = nil
            controller.profileImages = states(of: rounded)
        }
    }

    /// The picture as the tab shows it, idle and selected; untinted - the bar must not paint over a photo. Ringed when
    /// selected, except where the whole tab has a border (TabBarContrast, iOS 26+: Jan 2026-12-15)
    static func states(of picture: UIImage, ringed: Bool = !TabBarContrast.isAvailable) -> (idle: UIImage, selected: UIImage) {
        let idle = draw(picture, ring: nil)
        return (idle, ringed ? draw(picture, ring: TabBarStyle.selectedIcon) : idle)
    }

    private static func draw(_ picture: UIImage, ring: UIColor?) -> UIImage {
        let image = UIGraphicsImageRenderer(size: CGSize(width: canvas, height: canvas + liftBelow)).image { _ in
            let inset = ringGap + ringWidth
            picture.draw(in: CGRect(x: inset, y: inset, width: size, height: size))
            if let ring {
                ring.setStroke()
                let ringRect = CGRect(x: ringWidth / 2, y: ringWidth / 2, width: canvas - ringWidth, height: canvas - ringWidth)
                let path = UIBezierPath(ovalIn: ringRect)
                path.lineWidth = ringWidth
                path.stroke()
            }
        }
        return image.withRenderingMode(.alwaysOriginal)
    }

    /// The picture cut to the circle: a wide or a tall one keeps its proportions, what is outside is cut off
    static func round(_ image: UIImage) -> UIImage {
        UIGraphicsImageRenderer(size: CGSize(width: size, height: size)).image { _ in
            UIBezierPath(ovalIn: CGRect(x: 0, y: 0, width: size, height: size)).addClip()
            image.draw(in: filling(image.size))
        }
    }

    /// Pure (TabBarTests): where a picture of this size lies so that it fills the circle, centred - as the button in the
    /// top bar shows it (AvatarButton, `scaleAspectFill`)
    static func filling(_ picture: CGSize) -> CGRect {
        guard picture.width > 0, picture.height > 0 else { return CGRect(x: 0, y: 0, width: size, height: size) }
        let scale = max(size / picture.width, size / picture.height)
        let width = picture.width * scale, height = picture.height * scale
        return CGRect(x: (size - width) / 2, y: (size - height) / 2, width: width, height: height)
    }

    private static func initialsImage(_ initials: String) -> UIImage {
        UIGraphicsImageRenderer(size: CGSize(width: size, height: size)).image { _ in
            Brand.primaryUIColor.setFill()
            UIBezierPath(ovalIn: CGRect(x: 0, y: 0, width: size, height: size)).fill()
            let text = NSAttributedString(string: String(initials.prefix(1)), attributes: [
                .font: UIFont.systemFont(ofSize: 13, weight: .semibold),
                .foregroundColor: UIColor.white,
            ])
            let textSize = text.size()
            text.draw(at: CGPoint(x: (size - textSize.width) / 2, y: (size - textSize.height) / 2))
        }
    }
}
