import HotwireNative
import ImageIO
import UIKit
import WebKit

/// The loading state of a web screen (Jan's F6/F7, 2026-12-05 - docs/features/mobile-apps/native-chrome.md "Loading
/// state"): the page's own white with nothing on it while a new page loads; the animated logo in the middle of the
/// content area (below the top bar, above the tab bar) only when it takes longer than `spinnerDelay` - a fast page
/// never flashes it; the page fades in over `fadeDuration` when it arrives on that blank screen - a new screen, and a
/// reload of a screen Hotwire covers with an empty screenshot (the Add tab's re-tap: white, then the fresh form popped in
/// - Jan's "blip blink", F7). No fade where a page is on screen until the new one is there: Back (Hotwire shows the
/// screenshot it took when the screen was left), a loaded tab, a pull to refresh. Android: PageLoading.kt, the same
/// numbers.
///
/// The indicator is "A-sweep" (Jan's pick, 2026-12-05): the exact logo with its minute hand sweeping one lap a second,
/// a seamless loop (`LoadingSweep.apng`, 24 frames at 192 px = 3x of 64; under Reduce Motion the still logo
/// `LoadingSweepStatic.png`). Our own logo + code-made motion; the source lives in Jan's msp-instagram project
/// (`content/labs/SP1/A-sweep/`, also the Lottie JSON and the frames).
///
/// Before, Hotwire's grey spinner was centred on the whole screen and the page popped in.
@MainActor
final class LoadingState {
    static let spinnerDelay: TimeInterval = 0.4
    static let fadeDuration: TimeInterval = 0.15
    /// The logo's side (Android: the same in dp)
    static let indicatorSize: CGFloat = 52

    /// A page fades in when it arrives on a blank screen: no screenshot of a page under it, no pull to refresh (the page
    /// stays visible then), and not under Reduce Motion
    nonisolated static func fades(screenshotHasPage: Bool, refreshing: Bool, reduceMotion: Bool) -> Bool {
        !screenshotHasPage && !refreshing && !reduceMotion
    }

    private let indicator = LoadingSweepView()

    private weak var visitableView: VisitableView?
    private var pendingSpinner: DispatchWorkItem?
    private var hasShownPage = false
    /// Hotwire takes a screenshot of the web view when it leaves this screen and covers the screen with it until the
    /// next render; before a page was ever shown here that screenshot is empty
    private var screenshotHasPage = false

    func install(in visitableView: VisitableView) {
        self.visitableView = visitableView
        visitableView.addSubview(indicator)
        let content = visitableView.safeAreaLayoutGuide
        NSLayoutConstraint.activate([
            indicator.centerXAnchor.constraint(equalTo: content.centerXAnchor),
            indicator.centerYAnchor.constraint(equalTo: content.centerYAnchor),
            indicator.widthAnchor.constraint(equalToConstant: Self.indicatorSize),
            indicator.heightAnchor.constraint(equalToConstant: Self.indicatorSize)
        ])
    }

    /// A request started: the logo after the delay (none while the pull-to-refresh control spins)
    func loadingStarted() {
        pendingSpinner?.cancel()
        let work = DispatchWorkItem { [weak self] in
            guard let self, let view = self.visitableView, !view.isRefreshing else { return }
            view.bringSubviewToFront(self.indicator)
            self.indicator.show()
        }
        pendingSpinner = work
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.spinnerDelay, execute: work)
    }

    func loadingEnded() {
        pendingSpinner?.cancel()
        pendingSpinner = nil
        indicator.hide()
    }

    /// The page is in the web view (Hotwire has just taken the blank screen or the screenshot away)
    func pageRendered(in webView: WKWebView?) {
        hasShownPage = true
        let refreshing = visitableView?.isRefreshing ?? false
        guard let webView, Self.fades(screenshotHasPage: screenshotHasPage, refreshing: refreshing, reduceMotion: UIAccessibility.isReduceMotionEnabled) else { return }

        webView.alpha = 0
        UIView.animate(withDuration: Self.fadeDuration, delay: 0, options: [.allowUserInteraction, .curveEaseOut]) {
            webView.alpha = 1
        }
    }

    /// The web view leaves this screen (a push over it, a tab start-over): Hotwire's screenshot of it now holds a page
    /// when one was shown
    func webViewWillLeave() {
        if hasShownPage {
            screenshotHasPage = true
        }
    }

    /// The tab's one web view arrives on this screen: a fade another screen started never leaves it see-through here
    func webViewActivated(_ webView: WKWebView) {
        webView.layer.removeAllAnimations()
        webView.alpha = 1
    }
}

/// A-sweep on screen: animated only while it is shown and in a window (no CPU spent off screen), the still logo under
/// Reduce Motion. The frames are decoded once for the whole app.
final class LoadingSweepView: UIImageView {
    /// The APNG's frames and one lap's length; nil when the file is missing or unreadable (then the still logo shows)
    static let animation: (frames: [UIImage], duration: TimeInterval)? = {
        guard let url = Bundle.main.url(forResource: "LoadingSweep", withExtension: "apng"),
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
    }()

    static let still: UIImage? = Bundle.main.path(forResource: "LoadingSweepStatic", ofType: "png").flatMap { path in
        UIImage(contentsOfFile: path).flatMap { $0.cgImage.map { UIImage(cgImage: $0, scale: 3, orientation: .up) } }
    }

    private var shown = false

    init() {
        super.init(frame: .zero)
        translatesAutoresizingMaskIntoConstraints = false
        contentMode = .scaleAspectFit
        isHidden = true
        isAccessibilityElement = false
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
        if !UIAccessibility.isReduceMotionEnabled, let animation = Self.animation {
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
            image = Self.still
        }
    }
}
