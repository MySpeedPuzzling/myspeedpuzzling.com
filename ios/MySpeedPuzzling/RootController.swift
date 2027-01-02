import HotwireNative
import UIKit

/// The window's root: the card, the tab bar controller with everything of the app in it, and under it the place of the
/// menu, which moves the card as one piece (SideMenu.swift, docs/features/mobile-apps/native-chrome.md "The card"). In a
/// build without that menu the place stays empty and hidden.
///
/// Two views around the content, because a shadow and cut corners exclude each other on one: `card` is moved and carries
/// the shadow, `clip` in it cuts the corners. At rest neither does anything, the app looks as if the content were the root.
/// The content is never resized for a movement, so its insets and the page's height stay as they are.
final class RootController: UIViewController {
    let content: UIViewController
    let card = UIView()
    let clip = UIView()
    /// The menu's page lies in here (SideMenuPage), as wide as the card goes aside
    let menuHost = UIView()
    /// Behind the clock: the menu's lines go under it when they are scrolled, never through it
    private let menuClock = UIView()
    private lazy var menuClockBottom = menuClock.bottomAnchor.constraint(equalTo: view.safeAreaLayoutGuide.topAnchor)
    private(set) lazy var menuWidth = menuHost.widthAnchor.constraint(equalToConstant: 0)
    /// VoiceOver's two-finger scrub; true when it closed something
    var onAccessibilityEscape: () -> Bool = { false }

    /// The window has another size (an iPad's window, turned or dragged)
    var onResize: () -> Void = {}
    private var laidOutSize: CGSize?

    static let corners: CGFloat = 44

    init(content: UIViewController) {
        self.content = content
        super.init(nibName: nil, bundle: nil)
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) {
        fatalError("init(coder:) is not used")
    }

    override func viewDidLoad() {
        super.viewDidLoad()
        view.backgroundColor = Palette.page

        menuHost.isHidden = true
        menuHost.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(menuHost)
        NSLayoutConstraint.activate([
            menuHost.topAnchor.constraint(equalTo: view.topAnchor),
            menuHost.bottomAnchor.constraint(equalTo: view.bottomAnchor),
            menuHost.leadingAnchor.constraint(equalTo: view.leadingAnchor),
            menuWidth,
        ])

        menuClock.backgroundColor = Palette.menuGround
        menuClock.isUserInteractionEnabled = false
        menuClock.translatesAutoresizingMaskIntoConstraints = false
        // Above the menu's page, whenever that is put in
        menuClock.layer.zPosition = 1
        menuHost.addSubview(menuClock)
        NSLayoutConstraint.activate([
            menuClock.topAnchor.constraint(equalTo: menuHost.topAnchor),
            menuClock.leadingAnchor.constraint(equalTo: menuHost.leadingAnchor),
            menuClock.trailingAnchor.constraint(equalTo: menuHost.trailingAnchor),
            menuClockBottom,
        ])

        addChild(content)
        fill(view, with: card)
        fill(card, with: clip)
        fill(clip, with: content.view)
        content.didMove(toParent: self)

        if traitCollection.userInterfaceIdiom == .pad {
            let tell = { (tabs: UIViewController) in CrashReporting.window(isWide: tabs.traitCollection.horizontalSizeClass == .regular) }
            content.registerForTraitChanges([UITraitHorizontalSizeClass.self]) { (tabs: UIViewController, _) in tell(tabs) }
            tell(content)
        }
    }

    override func viewWillLayoutSubviews() {
        super.viewWillLayoutSubviews()
        (content as? MspTabBarController)?.placeTabs(width: view.bounds.width, isWide: traitCollection.horizontalSizeClass == .regular)
    }

    override func viewDidLayoutSubviews() {
        super.viewDidLayoutSubviews()
        menuClockBottom.constant = windowControlsHeight
        let before = laidOutSize
        laidOutSize = view.bounds.size
        guard let before, before != view.bounds.size else { return }
        ActionListButton.windowChanged()
        onResize()
    }

    /// How far the three dots of an iPad's window reach below the clock: the menu lies in their corner. The card does not need
    /// it, a navigation bar moves its buttons beside them by itself. 0 on an iPhone and in a window without them
    var windowControlsHeight: CGFloat {
        guard #available(iOS 26.0, *), traitCollection.userInterfaceIdiom == .pad else { return 0 }
        return max(0, view.edgeInsets(for: .safeArea(cornerAdaptation: .vertical)).top - view.safeAreaInsets.top)
    }

    /// Constraints, not frames: a frame set while the card is moved aside would fight with its transform
    func fill(_ outer: UIView, with inner: UIView) {
        inner.translatesAutoresizingMaskIntoConstraints = false
        outer.addSubview(inner)
        NSLayoutConstraint.activate([
            inner.topAnchor.constraint(equalTo: outer.topAnchor),
            inner.bottomAnchor.constraint(equalTo: outer.bottomAnchor),
            inner.leadingAnchor.constraint(equalTo: outer.leadingAnchor),
            inner.trailingAnchor.constraint(equalTo: outer.trailingAnchor),
        ])
    }

    /// Corners and shadow while the card is moved aside, nothing of it at rest
    func setAside(_ aside: Bool) {
        view.backgroundColor = aside ? Palette.menuGround : Palette.page
        clip.layer.cornerCurve = .continuous
        clip.layer.cornerRadius = aside ? Self.corners : 0
        clip.clipsToBounds = aside
        card.layer.shadowColor = Palette.cardShadow.resolvedColor(with: view.traitCollection).cgColor
        card.layer.shadowOffset = .zero
        card.layer.shadowRadius = 17
        card.layer.shadowOpacity = aside ? 0.2 : 0
        // Drawn from a path: without one the system looks for the outline in every frame
        card.layer.shadowPath = aside ? UIBezierPath(roundedRect: card.bounds, cornerRadius: Self.corners).cgPath : nil
    }

    override func accessibilityPerformEscape() -> Bool {
        onAccessibilityEscape() || super.accessibilityPerformEscape()
    }

    /// An iPad paints the strip behind the clock itself while the page has said its colour (TopStrip.swift), so the clock goes by
    /// that colour. Left to the system it stayed black above a photo on an iPad mini on its side. nil = the system chooses
    private(set) var clock: UIStatusBarStyle?

    /// Asked whenever the strip or the page in front changes
    func fitClock() {
        let stack = (content as? UITabBarController)?.selectedViewController as? UINavigationController
        let webView = (stack?.topViewController as? Visitable)?.visitableView.webView as? MspWebView
        let fits = webView?.window == nil ? nil : webView?.topStrip?.clock
        guard fits != clock else { return }
        clock = fits
        setNeedsStatusBarAppearanceUpdate()
    }

    override var childForStatusBarStyle: UIViewController? { clock == nil ? content : nil }
    override var preferredStatusBarStyle: UIStatusBarStyle { clock ?? super.preferredStatusBarStyle }

    // What the system asks the window's root is the content's to answer
    override var childForStatusBarHidden: UIViewController? { content }
    override var childForHomeIndicatorAutoHidden: UIViewController? { content }
    override var childForScreenEdgesDeferringSystemGestures: UIViewController? { content }
}
