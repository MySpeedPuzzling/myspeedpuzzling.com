import HotwireNative
import ImageIO
import UIKit
import WebKit

/// The loading state of a web screen (Jan's F6/F7 and F13, 2026-12-05 - docs/features/mobile-apps/native-chrome.md
/// "Loading state"). Android: PageLoading.kt, the same numbers.
///
/// - A new page loads on the page's own white with nothing on it. The animated logo (in the middle of the content area,
///   below the top bar, above the tab bar) starts only after `logoDelay` and fades in over `logoFadeIn` on an ease-in
///   curve; a page arriving in its first `logoCommit` (under 10 % opacity) takes it away at once, unseen.
/// - From then on the logo stays at least `logoMinVisible`: a page arriving in that time waits under it, then the logo
///   and the page cross-fade (`fadeDuration`) - never a logo that blinks off right after it appeared (F13: "what did
///   just blip there?").
/// - The logo shows only over a blank screen. Where Hotwire covers the screen with its screenshot of a page (Back, a
///   reload in place of a page that was left once) or the pull-to-refresh control spins, there is no logo and no fade:
///   the fresh page replaces the picture at once.
/// - The page fades in over `fadeDuration` when it arrives on a blank screen (a new screen, the Add tab's re-tap - F7).
/// - Reduce Motion: the still logo, no fades - it appears after the delay, stays `logoMinVisible`, and the page replaces it.
///
/// The indicator is "A-sweep" (Jan's pick, 2026-12-05): the exact logo with its minute hand sweeping one lap a second,
/// a seamless loop (`LoadingSweep.apng`, 24 frames at 192 px = 3x of 64; under Reduce Motion the still logo
/// `LoadingSweepStatic.png`). Our own logo + code-made motion; the source lives in Jan's msp-instagram project
/// (`content/labs/SP1/A-sweep/`, also the Lottie JSON and the frames).
@MainActor
final class LoadingState {
    /// How long a blank screen waits before the logo starts to fade in
    nonisolated static let logoDelay: TimeInterval = 0.8
    /// The logo's fade-in, on the `logoCurve` ease-in
    nonisolated static let logoFadeIn: TimeInterval = 0.25
    /// Up to here into its fade-in the logo is still under 10 % opacity (the ease-in curve is at ~8.5 %): a page arriving
    /// now takes it away at once, unseen. From here on it counts as shown.
    nonisolated static let logoCommit: TimeInterval = 0.06
    /// From there, the logo stays at least this long
    nonisolated static let logoMinVisible: TimeInterval = 0.4
    /// The page's fade-in and the logo's fade-out
    nonisolated static let fadeDuration: TimeInterval = 0.15
    /// A load this long says so under the logo ("This is taking longer than usual"): waiting is never silent
    nonisolated static let slowHintDelay: TimeInterval = 8
    /// The logo's side (Android: the same in dp)
    static let indicatorSize: CGFloat = 52
    /// CSS `ease-in`, the same curve as Android's PathInterpolator(0.42, 0, 1, 1)
    static let logoCurve = UICubicTimingParameters(controlPoint1: CGPoint(x: 0.42, y: 0), controlPoint2: CGPoint(x: 1, y: 1))

    /// A logo may show only over a blank screen: not over Hotwire's screenshot of a page, not under pull to refresh
    nonisolated static func showsLogo(screenshotHasPage: Bool, refreshing: Bool) -> Bool {
        !screenshotHasPage && !refreshing
    }

    /// A page fades in when it arrives on a blank screen: no screenshot of a page under it, no pull to refresh (the page
    /// stays visible then), and not under Reduce Motion
    nonisolated static func fades(screenshotHasPage: Bool, refreshing: Bool, reduceMotion: Bool) -> Bool {
        !screenshotHasPage && !refreshing && !reduceMotion
    }

    /// Whether a page just rendered arrives on a blank screen (and so fades in): a load of its own started over a blank
    /// cover (`loadStartedOnBlank`, from `loadingStarted`); a render without one (nil - Hotwire started no load: a copy
    /// from the page cache on Back, a refresh of the page on screen, stage B's morphing refresh) only where neither a page
    /// nor Hotwire's screenshot of one is on screen
    nonisolated static func arrivesOnBlank(loadStartedOnBlank: Bool?, pageOnScreen: Bool, screenshotHasPage: Bool) -> Bool {
        loadStartedOnBlank ?? (!pageOnScreen && !screenshotHasPage)
    }

    /// Whether the logo counts as shown, given how long ago it started (nil: it never did): past `logoCommit` into its
    /// fade-in; under Reduce Motion (no fade, the still logo at once) from its start
    nonisolated static func logoShown(sinceLogoStarted: TimeInterval?, reduceMotion: Bool) -> Bool {
        guard let since = sinceLogoStarted else { return false }
        return since >= (reduceMotion ? 0 : logoCommit)
    }

    /// How long a page that has just arrived waits before it replaces the logo. 0 when the logo is not shown yet (it goes
    /// at once, unseen); a shown logo stays until it has been there `logoMinVisible`.
    nonisolated static func revealHold(sinceLogoStarted: TimeInterval?, reduceMotion: Bool) -> TimeInterval {
        guard let since = sinceLogoStarted, logoShown(sinceLogoStarted: since, reduceMotion: reduceMotion) else { return 0 }
        let shownAt = reduceMotion ? 0 : logoCommit
        return max(0, shownAt + logoMinVisible - since)
    }

    private let indicator = LoadingSweepView()
    private let slowHint: UILabel = {
        let label = UILabel()
        label.translatesAutoresizingMaskIntoConstraints = false
        label.font = .preferredFont(forTextStyle: .subheadline)
        label.adjustsFontForContentSizeCategory = true
        label.textColor = .secondaryLabel
        label.textAlignment = .center
        label.numberOfLines = 0
        label.isHidden = true
        return label
    }()
    private var pendingHint: DispatchWorkItem?

    private weak var visitableView: VisitableView?
    private var pendingLogo: DispatchWorkItem?
    /// When the logo started to fade in (CACurrentMediaTime), nil while it is not on screen
    private var logoStartedAt: CFTimeInterval?
    /// Counts the logo's starts: a hide scheduled for one never takes down the next
    private var logoGeneration = 0
    private var logoFadeIn: UIViewPropertyAnimator?
    /// Hotwire took the loading screen down (hideVisitableActivityIndicator): the render comes right after it, or an error
    private var loadingEnding = false
    /// A page was rendered on this screen and the web view is still here
    private(set) var pageOnScreen = false
    /// The current load started over a blank cover (Hotwire's empty screenshot), so its page fades in
    private var loadOnBlank: Bool?
    private var hasShownPage = false
    /// Hotwire takes a screenshot of the web view when it leaves this screen and covers the screen with it until the
    /// next render; before a page was ever shown here that screenshot is empty
    private var screenshotHasPage = false

    func install(in visitableView: VisitableView) {
        self.visitableView = visitableView
        visitableView.addSubview(indicator)
        visitableView.addSubview(slowHint)
        let content = visitableView.safeAreaLayoutGuide
        NSLayoutConstraint.activate([
            indicator.centerXAnchor.constraint(equalTo: content.centerXAnchor),
            indicator.centerYAnchor.constraint(equalTo: content.centerYAnchor),
            indicator.widthAnchor.constraint(equalToConstant: Self.indicatorSize),
            indicator.heightAnchor.constraint(equalToConstant: Self.indicatorSize),
            slowHint.topAnchor.constraint(equalTo: indicator.bottomAnchor, constant: 16),
            slowHint.leadingAnchor.constraint(equalTo: content.leadingAnchor, constant: 32),
            slowHint.trailingAnchor.constraint(equalTo: content.trailingAnchor, constant: -32)
        ])
    }

    /// A request started (Hotwire's visitDidStart; it has just covered the screen with its screenshot - a page's, or an
    /// empty one): the logo after the delay, only over a blank screen
    func loadingStarted() {
        pendingLogo?.cancel()
        pendingLogo = nil
        loadingEnding = false
        let refreshing = visitableView?.isRefreshing ?? false
        loadOnBlank = !screenshotHasPage && !refreshing
        guard logoStartedAt == nil, Self.showsLogo(screenshotHasPage: screenshotHasPage, refreshing: refreshing) else { return }

        let work = DispatchWorkItem { [weak self] in
            guard let self, let view = self.visitableView, !view.isRefreshing else { return }
            self.pendingLogo = nil
            self.startLogo(in: view)
        }
        pendingLogo = work
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.logoDelay, execute: work)
    }

    /// The screen is shown and no page was ever here: a filter changed on a page opens a new screen, and Hotwire starts no
    /// loading state for it (it takes the visit for a refresh of the page on screen) - it stayed plain white
    func screenAppeared() {
        guard !hasShownPage, logoStartedAt == nil, pendingLogo == nil else { return }
        loadingStarted()
    }

    /// Hotwire takes the loading screen down - right before it reports the render (then `pageRendered` takes the logo
    /// away with the page coming in), or on an error (then the logo goes at once)
    func loadingEnded() {
        pendingLogo?.cancel()
        pendingLogo = nil
        loadingEnding = true
        DispatchQueue.main.async { [weak self] in
            guard let self, self.loadingEnding else { return }
            self.loadingEnding = false
            self.loadOnBlank = nil
            self.hideLogo(after: 0, animated: false)
            // A failed visit: Hotwire clears its screenshot and shows the empty one (visitDidFail) - a retry loads on white
            self.screenshotHasPage = false
        }
    }

    /// The page is in the web view (Hotwire has just taken the blank screen or the screenshot away)
    func pageRendered(in webView: WKWebView?) {
        pendingLogo?.cancel()
        pendingLogo = nil
        loadingEnding = false
        hasShownPage = true
        let reduceMotion = UIAccessibility.isReduceMotionEnabled
        let refreshing = visitableView?.isRefreshing ?? false
        // A render without a load of its own: a refresh of the page on screen changes nothing visible here, a copy from
        // the page cache on Back replaces the screenshot of the same page; only a blank screen fades it in
        let onBlank = Self.arrivesOnBlank(loadStartedOnBlank: loadOnBlank, pageOnScreen: pageOnScreen, screenshotHasPage: screenshotHasPage)
        loadOnBlank = nil
        pageOnScreen = true

        let since = logoStartedAt.map { CACurrentMediaTime() - $0 }
        let hold = Self.revealHold(sinceLogoStarted: since, reduceMotion: reduceMotion)
        // A shown logo cross-fades with the page after its minimum time; one not shown yet goes at once
        hideLogo(after: hold, animated: !reduceMotion && Self.logoShown(sinceLogoStarted: since, reduceMotion: reduceMotion))

        guard let webView else { return }
        let fades = Self.fades(screenshotHasPage: !onBlank, refreshing: refreshing, reduceMotion: reduceMotion)
        guard fades || hold > 0 else { return }

        webView.layer.removeAllAnimations()
        webView.alpha = 0
        if fades {
            UIView.animate(withDuration: Self.fadeDuration, delay: hold, options: [.allowUserInteraction, .curveEaseOut]) {
                webView.alpha = 1
            }
        } else {
            // Reduce Motion: the page replaces the logo at once when its time is up
            DispatchQueue.main.asyncAfter(deadline: .now() + hold) { [weak webView] in
                webView?.alpha = 1
            }
        }
    }

    /// The web view leaves this screen (a push over it, a tab start-over): Hotwire's screenshot of it now holds a page
    /// when one was shown
    func webViewWillLeave() {
        if hasShownPage {
            screenshotHasPage = true
        }
        pageOnScreen = false
        pendingLogo?.cancel()
        pendingLogo = nil
        hideLogo(after: 0, animated: false)
    }

    /// Hotwire's picture of the page was taken away: the screen waits like a blank one, with the logo when it takes long
    func pictureTakenAway() {
        screenshotHasPage = false
    }

    /// The tab's one web view arrives on this screen: a fade another screen started never leaves it see-through here
    func webViewActivated(_ webView: WKWebView) {
        webView.layer.removeAllAnimations()
        webView.alpha = 1
    }

    private func scheduleSlowHint(in view: VisitableView) {
        pendingHint?.cancel()
        let work = DispatchWorkItem { [weak self, weak view] in
            guard let self, let view, self.logoStartedAt != nil else { return }
            self.slowHint.text = AppLanguage.text("loading.slow")
            view.bringSubviewToFront(self.slowHint)
            self.slowHint.isHidden = false
            if view.window != nil {
                UIAccessibility.post(notification: .announcement, argument: self.slowHint.text)
            }
        }
        pendingHint = work
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.slowHintDelay - Self.logoDelay, execute: work)
    }

    private func startLogo(in view: VisitableView) {
        logoGeneration += 1
        logoFadeIn?.stopAnimation(true)
        logoFadeIn = nil
        indicator.layer.removeAllAnimations()
        view.bringSubviewToFront(indicator)
        logoStartedAt = CACurrentMediaTime()
        indicator.show()
        scheduleSlowHint(in: view)
        guard !UIAccessibility.isReduceMotionEnabled else {
            indicator.alpha = 1
            return
        }
        indicator.alpha = 0
        let fadeIn = UIViewPropertyAnimator(duration: Self.logoFadeIn, timingParameters: Self.logoCurve)
        fadeIn.addAnimations { [indicator] in indicator.alpha = 1 }
        fadeIn.startAnimation()
        logoFadeIn = fadeIn
    }

    /// The logo goes after `delay` (its minimum time on screen): faded out from wherever its fade-in got to, or at once
    private func hideLogo(after delay: TimeInterval, animated: Bool) {
        guard logoStartedAt != nil else { return }
        logoStartedAt = nil
        pendingHint?.cancel()
        pendingHint = nil
        slowHint.isHidden = true
        let generation = logoGeneration
        let hide = { [weak self] in
            // A new load started the logo again meanwhile: that one stays
            guard let self, self.logoGeneration == generation else { return }
            self.logoFadeIn?.stopAnimation(true)
            self.logoFadeIn = nil
            let indicator = self.indicator
            guard animated else {
                indicator.layer.removeAllAnimations()
                indicator.hide()
                return
            }
            UIView.animate(withDuration: Self.fadeDuration, delay: 0, options: [.beginFromCurrentState, .curveEaseIn]) {
                indicator.alpha = 0
            } completion: { [weak self] _ in
                guard let self, self.logoGeneration == generation, self.logoStartedAt == nil else { return }
                indicator.hide()
            }
        }
        if delay > 0 {
            DispatchQueue.main.asyncAfter(deadline: .now() + delay, execute: hide)
        } else {
            hide()
        }
    }
}

/// A-sweep on screen: animated only while it is shown and in a window (no CPU spent off screen), the still logo under
/// Reduce Motion. The frames are decoded once for the whole app.
final class LoadingSweepView: UIImageView {
    /// One picture for each look: the dark one has a pale edge (tools/store-assets/icon/build_dark_logo.py)
    struct Picture {
        /// The APNG's frames and one lap's length; nil when the file is missing or unreadable (then the still logo shows)
        let animation: (frames: [UIImage], duration: TimeInterval)?
        let still: UIImage?

        init(moving: String, still: String) {
            animation = Self.read(moving)
            self.still = Bundle.main.path(forResource: still, ofType: "png").flatMap { path in
                UIImage(contentsOfFile: path).flatMap { $0.cgImage.map { UIImage(cgImage: $0, scale: 3, orientation: .up) } }
            }
        }

        private static func read(_ name: String) -> (frames: [UIImage], duration: TimeInterval)? {
            guard let url = Bundle.main.url(forResource: name, withExtension: "apng"),
                  let source = CGImageSourceCreateWithURL(url as CFURL, nil) else { return nil }
            var frames: [UIImage] = []
            var duration: TimeInterval = 0
            for index in 0..<CGImageSourceGetCount(source) {
                guard let image = CGImageSourceCreateImageAtIndex(source, index, nil) else { return nil }
                frames.append(UIImage(cgImage: image, scale: 3, orientation: .up))
                let properties = CGImageSourceCopyPropertiesAtIndex(source, index, nil) as? [CFString: Any]
                let png = properties?[kCGImagePropertyPNGDictionary] as? [CFString: Any]
                let delay = (png?[kCGImagePropertyAPNGUnclampedDelayTime] ?? png?[kCGImagePropertyAPNGDelayTime]) as? Double
                duration += delay.flatMap { $0 > 0 ? $0 : nil } ?? 1.0 / 24
            }
            return frames.count > 1 ? (frames, duration) : nil
        }
    }

    static let light = Picture(moving: "LoadingSweep", still: "LoadingSweepStatic")
    static let dark = Picture(moving: "LoadingSweepDark", still: "LoadingSweepStaticDark")

    private var shown = false

    init() {
        super.init(frame: .zero)
        translatesAutoresizingMaskIntoConstraints = false
        contentMode = .scaleAspectFit
        isHidden = true
        isAccessibilityElement = false
        registerForTraitChanges([UITraitUserInterfaceStyle.self]) { (logo: LoadingSweepView, _) in
            guard logo.shown else { return }
            logo.stopAnimating()
            logo.play()
        }
    }

    required init?(coder: NSCoder) {
        fatalError("init(coder:) has not been implemented")
    }

    func show() {
        shown = true
        isHidden = false
        play()
    }

    func hide() {
        shown = false
        stopAnimating()
        isHidden = true
    }

    override func didMoveToWindow() {
        super.didMoveToWindow()
        if window == nil {
            stopAnimating()
        } else if shown {
            play()
        }
    }

    private func play() {
        let picture = traitCollection.userInterfaceStyle == .dark ? Self.dark : Self.light
        if !UIAccessibility.isReduceMotionEnabled, let animation = picture.animation {
            image = animation.frames.first
            animationImages = animation.frames
            animationDuration = animation.duration
            animationRepeatCount = 0
            if window != nil, !isAnimating {
                startAnimating()
            }
        } else {
            stopAnimating()
            animationImages = nil
            image = picture.still
        }
    }
}
