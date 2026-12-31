import HotwireNative
import UIKit
import WebKit

/// The menu "the page slides aside" (docs/features/mobile-apps/native-chrome.md "The menu under the card"): the whole app
/// lies on one card (RootController), the ☰ or a finger moves it to the right, and the menu's page lies under it. Exists
/// only in a build with `MSP_SIDE_MENU`, and works only on a page whose bar shows the ☰ of the style `side-menu`: the
/// site decides with each page whether it sends that one or the ☰ of before (the menu as a sheet).
///
/// The card is only ever moved, never resized: the bars and the page keep their insets. Corners, shadow and dimming are
/// there only while it is aside.
@MainActor
final class SideMenu: NSObject {
    static weak var shared: SideMenu?

    private let root: RootController
    private let tabs: HotwireTabBarController
    let page: SideMenuPage

    /// 0 = closed, 1 = open; while something moves, where it goes
    private(set) var isOpen = false
    /// The card is not at rest over the menu: corners, shadow, dimming are on
    private var isAside = false
    private var animator: UIViewPropertyAnimator?
    /// The finger's start, while it holds the card
    private var dragStart: CGFloat?
    /// What waits for the closed card: a sheet, the browser
    private var afterClose: (() -> Void)?
    /// The page's scroll view that went deaf for a tap on the clock while the menu is open
    private weak var deafScrollView: UIScrollView?
    private var firstLoad: DispatchWorkItem?
    /// Pages whose bar shows the menu's ☰ now
    private let offering = NSHashTable<UIViewController>.weakObjects()

    private let dimming = UIControl()
    private lazy var pan: UIPanGestureRecognizer = {
        let pan = UIPanGestureRecognizer(target: self, action: #selector(dragged(_:)))
        pan.maximumNumberOfTouches = 1
        pan.delegate = self
        return pan
    }()

    init(root: RootController, tabs: HotwireTabBarController) {
        self.root = root
        self.tabs = tabs
        page = SideMenuPage(in: root, host: root.menuHost)
        super.init()

        root.loadViewIfNeeded()
        dimming.backgroundColor = Palette.dimming
        dimming.alpha = 0
        dimming.isUserInteractionEnabled = false
        dimming.isAccessibilityElement = false
        dimming.accessibilityTraits = .button
        dimming.accessibilityIdentifier = "side-menu-close"
        dimming.addAction(UIAction { [weak self] _ in self?.close() }, for: .touchUpInside)
        root.fill(root.clip, with: dimming)
        root.fill(dimming, with: CardEdge())
        root.menuHost.isHidden = false
        root.menuHost.isUserInteractionEnabled = false
        root.menuHost.accessibilityElementsHidden = true
        place(0)
        root.onAccessibilityEscape = { [weak self] in
            guard let self, isOpen else { return false }
            close()
            return true
        }
        root.view.addGestureRecognizer(pan)
        root.onResize = { [weak self] in self?.windowChanged() }

        page.onProposal = { [weak self] in self?.open($0) }
        page.policy = { [weak self] action in
            guard let navigator = self?.tabs.activeNavigator else { return .allow }
            return navigator.session(navigator.session, decidePolicyFor: action)
        }
        let center = NotificationCenter.default
        center.addObserver(self, selector: #selector(memoryIsShort), name: UIApplication.didReceiveMemoryWarningNotification, object: nil)
        center.addObserver(self, selector: #selector(refreshUnseen), name: UIApplication.didBecomeActiveNotification, object: nil)
    }

    private var motion: SideMenuMotion { SideMenuMotion(screenWidth: root.view.bounds.width) }
    private var progress: CGFloat { motion.progress(cardOffset: root.card.transform.tx) }

    // MARK: Who may open it

    /// Every page tells what its bar shows (NavButtonComponent); the first ☰ of the menu loads the menu's page in the
    /// background, after the tabs' own (TabPreload)
    func bar(of page: UIViewController, showsMenu: Bool) {
        guard showsMenu else {
            offering.remove(page)
            return
        }
        offering.add(page)
        guard self.page.screen == nil, firstLoad == nil else { return }
        let load = DispatchWorkItem { [weak self] in
            guard let self else { return }
            // Laid out as wide as it will be shown, so nothing in it moves at the first opening
            root.menuWidth.constant = motion.width
            root.view.layoutIfNeeded()
            self.page.loadIfNeeded()
        }
        firstLoad = load
        DispatchQueue.main.asyncAfter(deadline: .now() + 4, execute: load)
    }

    /// The Add tab never shows the ☰: its form holds typed words, and it is a place to finish something, not to leave from
    func isAdd(_ stack: UINavigationController?) -> Bool {
        guard let stack, let add = HotwireTab.all.first(where: { $0.name == "add" }) else { return false }
        return tabs.navigator(for: add)?.rootViewController === stack
    }

    /// The page in front is a tab's first one with the ☰ in its bar, and nothing lies over it or is on its way
    private var canOpen: Bool {
        let stack = tabs.activeNavigator.rootViewController
        guard tabs.presentedViewController == nil, stack.presentedViewController == nil, stack.transitionCoordinator == nil,
              stack.viewControllers.count == 1, let front = stack.topViewController else { return false }
        return offering.contains(front)
    }

    // MARK: Opening and closing

    func open() {
        guard canOpen else { return }
        move(open: true)
    }

    /// Also for whatever opens from outside while the menu is open - a push, a link, a quick action
    func close(then work: (() -> Void)? = nil) {
        guard isAside else {
            work?()
            return
        }
        if let work { afterClose = work }
        // Already on its way back
        if !isOpen, dragStart == nil { return }
        letGoOfTheFinger()
        move(open: false)
    }

    private func letGoOfTheFinger() {
        guard dragStart != nil else { return }
        dragStart = nil
        pan.isEnabled = false
        pan.isEnabled = true
    }

    /// A tapped line. A page of ours opens under the card on the tab in front, at once and without its own animation, and
    /// the card slides back over it. What comes over the page - a sheet, the browser - waits for the closed card
    private func open(_ proposal: VisitProposal) {
        let navigator = tabs.activeNavigator
        guard Self.opensUnderTheCard(proposal, baseURL: Environment.baseURL) else {
            close { navigator.route(proposal) }
            return
        }
        var properties = proposal.properties
        properties["animated"] = false
        navigator.route(VisitProposal(url: proposal.url, options: proposal.options, properties: properties))
        close()
    }

    static func opensUnderTheCard(_ proposal: VisitProposal, baseURL: URL) -> Bool {
        proposal.context == .default
            && proposal.url.host == baseURL.host && proposal.url.port == baseURL.port
            && proposal.properties["open_externally"] as? Bool != true
    }

    /// Signed in or out, another account: the menu's lines differ
    func contentsChanged() {
        guard page.screen != nil else { return }
        page.load()
    }

    /// The language was chosen in the menu, which has loaded in it by now: back to the page, which loads in it too
    func languageChanged() {
        guard isAside else {
            contentsChanged()
            return
        }
        tabs.activeNavigator.reload()
        close()
    }

    @objc private func memoryIsShort() {
        guard !isAside else { return }
        page.letGo()
    }

    /// Back in the app, or the menu just closed: old numbers and a page iOS has ended are renewed while nobody looks
    @objc private func refreshUnseen() {
        DispatchQueue.main.asyncAfter(deadline: .now() + 1) { [weak self] in
            guard let self, !isAside, page.screen != nil, page.isStale else { return }
            page.load()
        }
    }

    // MARK: Moving

    private func move(open: Bool, velocity: CGFloat = 0, fromFinger: Bool = false) {
        halt()
        isOpen = open
        if open { afterClose = nil }
        setAside(true)
        // At once, not when the card has arrived: what lies under the finger answers already
        dimming.isUserInteractionEnabled = open
        root.content.view.accessibilityElementsHidden = open
        root.menuHost.accessibilityElementsHidden = !open
        root.menuHost.isUserInteractionEnabled = open
        dimming.isAccessibilityElement = open
        dimming.accessibilityLabel = AppLanguage.text("menu.close")
        listenToTheClock(menuIsOpen: open)

        let target: CGFloat = open ? 1 : 0
        if UIAccessibility.isReduceMotionEnabled {
            UIView.transition(with: root.view, duration: 0.2, options: [.transitionCrossDissolve, .allowUserInteraction]) {
                self.place(target)
            } completion: { _ in
                // Not when it was sent the other way meanwhile
                if self.isOpen == open, self.animator == nil { self.arrived() }
            }
            return
        }

        let animator: UIViewPropertyAnimator
        if fromFinger {
            let speed = motion.springVelocity(from: progress, opens: open, velocity: velocity)
            let spring = UISpringTimingParameters(dampingRatio: 1, initialVelocity: CGVector(dx: speed, dy: 0))
            animator = UIViewPropertyAnimator(duration: 0.35, timingParameters: spring)
        } else {
            let curve = UICubicTimingParameters(controlPoint1: CGPoint(x: 0.2, y: 0.72), controlPoint2: CGPoint(x: 0.18, y: 1))
            animator = UIViewPropertyAnimator(duration: 0.29, timingParameters: curve)
        }
        animator.addAnimations { self.place(target) }
        animator.addCompletion { [weak self, weak animator] _ in
            guard let self, let animator, self.animator === animator else { return }
            self.animator = nil
            self.arrived()
        }
        self.animator = animator
        animator.startAnimation()
    }

    /// Where the strip with the buttons and an iPad's tabs ends: they share the navigation bar's row
    private var topStripEnd: CGFloat {
        guard let bar = (tabs.selectedViewController as? UINavigationController)?.navigationBar, bar.window != nil else { return tabs.view.safeAreaInsets.top }
        return max(tabs.view.safeAreaInsets.top, bar.convert(bar.bounds, to: root.view).maxY)
    }

    /// An iPad's window was turned or resized: the menu is as wide as it may be there, and the card lies where it belongs
    private func windowChanged() {
        page.keepClear(of: root.windowControlsHeight)
        guard isAside else { return }
        letGoOfTheFinger()
        halt()
        root.menuWidth.constant = motion.width
        place(isOpen ? 1 : 0)
        // The shadow is drawn from the card's outline
        root.card.layoutIfNeeded()
        root.setAside(true)
        if !isOpen { arrived() }
    }

    /// Stops where it is on the way
    private func halt() {
        animator?.stopAnimation(true)
        animator = nil
    }

    private func place(_ progress: CGFloat) {
        let motion = motion
        root.card.transform = progress == 0 ? .identity : CGAffineTransform(translationX: motion.cardOffset(progress), y: 0)
        root.menuHost.transform = CGAffineTransform(translationX: motion.menuOffset(progress), y: 0)
        root.menuHost.alpha = progress
        // How dark it gets is the colour's own (Palette)
        dimming.alpha = progress
    }

    private func arrived() {
        guard dragStart == nil else { return }
        if isOpen {
            UIAccessibility.post(notification: .screenChanged, argument: page.screen?.view)
            return
        }
        setAside(false)
        page.scrollToTop()
        UIAccessibility.post(notification: .screenChanged, argument: tabs.activeNavigator.rootViewController.navigationBar)
        let work = afterClose
        afterClose = nil
        work?()
        refreshUnseen()
    }

    private func setAside(_ aside: Bool) {
        guard isAside != aside else { return }
        isAside = aside
        if aside {
            root.menuWidth.constant = motion.width
            root.view.layoutIfNeeded()
            page.keepClear(of: root.windowControlsHeight)
            place(progress)
            root.view.endEditing(true)
            page.loadIfNeeded()
            page.tellOpened()
        }
        root.setAside(aside)
    }

    /// iOS scrolls to the top on a tap on the clock only when one scroll view on the screen listens to it
    private func listenToTheClock(menuIsOpen: Bool) {
        page.webView?.scrollView.scrollsToTop = menuIsOpen
        if menuIsOpen {
            guard deafScrollView == nil, let scrollView = tabs.activeNavigator.activeWebView.scrollView as UIScrollView?, scrollView.scrollsToTop else { return }
            scrollView.scrollsToTop = false
            deafScrollView = scrollView
        } else {
            deafScrollView?.scrollsToTop = true
            deafScrollView = nil
        }
    }

    // MARK: The finger

    @objc private func dragged(_ pan: UIPanGestureRecognizer) {
        switch pan.state {
        case .began:
            halt()
            setAside(true)
            dragStart = progress
            // From here, not from where the finger touched down: no jump by the way it took to be sure
            pan.setTranslation(.zero, in: root.view)
        case .changed:
            guard let dragStart else { return }
            place(motion.progress(from: dragStart, dragged: pan.translation(in: root.view).x))
        case .ended, .cancelled, .failed:
            guard dragStart != nil else { return }
            dragStart = nil
            let velocity = pan.state == .ended ? pan.velocity(in: root.view).x : 0
            move(open: SideMenuMotion.opens(progress: progress, velocity: velocity), velocity: velocity, fromFinger: true)
        default:
            break
        }
    }
}

extension SideMenu: UIGestureRecognizerDelegate {
    func gestureRecognizer(_ recognizer: UIGestureRecognizer, shouldReceive touch: UITouch) -> Bool {
        if isAside { return true }
        // The strip with the tabs in it slides them under the finger, and an iPad's window is moved by it
        if TabsPlace.isAtTop(in: tabs), touch.location(in: root.view).y < topStripEnd { return false }
        return canOpen && !Self.belongsToSomethingElse(touch.view, in: root.view)
    }

    func gestureRecognizerShouldBegin(_ recognizer: UIGestureRecognizer) -> Bool {
        let velocity = pan.velocity(in: root.view)
        let movement = velocity == .zero ? pan.translation(in: root.view) : velocity
        return SideMenuMotion.takes(movement, progress: progress)
    }

    /// The page's scrolling waits until this finger is known not to move the card - known after its first few points
    func gestureRecognizer(_ recognizer: UIGestureRecognizer, shouldBeRequiredToFailBy other: UIGestureRecognizer) -> Bool {
        other is UIPanGestureRecognizer && other.view is UIScrollView
    }

    /// A finger that starts on something sliding sideways moves that: a row of pills or a wide table of the page (WebKit
    /// gives each a scroll view of its own), a slider, the tab bar's glass
    static func belongsToSomethingElse(_ touched: UIView?, in root: UIView) -> Bool {
        var view = touched
        while let current = view, current !== root {
            if current is UITabBar || current is UISlider || current is UITextField { return true }
            if let scrollView = current as? UIScrollView, scrollView.isScrollEnabled, scrollView.contentSize.width > scrollView.bounds.width + 1 { return true }
            view = current.superview
        }
        return false
    }
}

/// The fine line along the card's left side and its two round corners. The other sides lie on the screen's rim, where a line
/// would only be seen as a stripe
private final class CardEdge: UIView {
    private let ring = UIView()

    init() {
        super.init(frame: .zero)
        isUserInteractionEnabled = false
        ring.layer.cornerCurve = .continuous
        ring.layer.cornerRadius = RootController.corners
        ring.layer.borderWidth = 1
        addSubview(ring)
        paint()
        registerForTraitChanges([UITraitUserInterfaceStyle.self]) { (edge: CardEdge, _) in edge.paint() }
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) has not been implemented") }

    override func layoutSubviews() {
        super.layoutSubviews()
        ring.frame = bounds
        // A continuous corner reaches about one and a half times its radius along the side
        let mask = CALayer()
        mask.backgroundColor = UIColor.black.cgColor
        mask.frame = CGRect(x: 0, y: 0, width: RootController.corners * 1.5, height: bounds.height)
        layer.mask = mask
    }

    /// A layer's colour does not follow the look by itself
    private func paint() {
        ring.layer.borderColor = Palette.cardEdge.resolvedColor(with: traitCollection).cgColor
    }
}

/// Bridge component "side-menu": only a name - the site then sends the menu's own ☰ (style `side-menu`)
final class SideMenuCapability: BridgeComponent {
    override class var name: String { "side-menu" }

    override func onReceive(message: Message) {}
}
