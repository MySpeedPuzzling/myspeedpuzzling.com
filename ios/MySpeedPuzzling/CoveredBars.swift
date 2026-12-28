import HotwireNative
import UIKit

/// Bridge component "bars" (docs/features/mobile-apps/native-chrome.md "One dark over page and bars"): a card or a question of
/// the page darkens the whole screen. The page draws that dark alone; the bars lie over the page, so they make way for it.
///
/// `prepare` {cover} at the tap, before anything moves: the page gets the room under both bars, answered by {top, bottom},
/// that room in points. `play` {to, ms, curve} with the page's first moving frame, `set` {dark} once per frame of a pull,
/// `done` when the last window is gone. Every other end of the page brings the bars back too (`CoveredBars.end`).
final class CoveredBarsComponent: BridgeComponent {
    override class var name: String { "bars" }

    override func onReceive(message: Message) {
        Task { @MainActor in
            guard let bars = (self.delegate?.destination as? MspWebViewController)?.coveredBars else { return }
            switch message.event {
            case "prepare":
                let data: CoveredBars.Prepare? = message.data()
                let room = bars.prepare(cover: data?.cover == "question" ? .question : .card)
                _ = try? await self.reply(to: "prepare", with: CoveredBars.Room(top: room.top, bottom: room.bottom))
            case "play":
                guard let play: CoveredBars.Play = message.data() else { return }
                bars.play(play)
            case "set":
                guard let set: CoveredBars.Pull = message.data() else { return }
                bars.pulled(dark: set.dark)
            case "done":
                bars.end()
            default:
                break
            }
        }
    }
}

/// Bridge component "overlay", on the iPhone only the net under "bars": the page says at once that nothing covers it any more,
/// whatever `bars` said before. Closing by system Back, its use on Android, does not exist here.
final class CoverComponent: BridgeComponent {
    override class var name: String { "overlay" }

    private struct Change: Decodable { let open: Bool? }

    override func onReceive(message: Message) {
        guard message.event == "change", let change: Change = message.data(), change.open == false else { return }
        Task { @MainActor in
            (self.delegate?.destination as? MspWebViewController)?.coveredBars.end()
        }
    }
}

/// The two bars over one page while a window of the page is open
@MainActor
final class CoveredBars {
    enum Cover { case card, question }

    struct Prepare: Decodable { let cover: String? }
    struct Play: Decodable {
        let to: Double
        let ms: Double
        let curve: String?
    }
    struct Pull: Decodable { let dark: Double }
    struct Room: Encodable { let top, bottom: CGFloat }

    /// The bottom bar's way back: the last part of closing, when the card has left its place
    nonisolated static let bottomBarReturns: TimeInterval = 0.06

    private unowned let screen: MspWebViewController
    private var cover: Cover?
    private var bars: [UIView] = []

    init(_ screen: MspWebViewController) { self.screen = screen }

    /// The page has the room under the bars: nobody else may put the covered edges back meanwhile
    var isOpen: Bool { cover != nil }

    func prepare(cover: Cover) -> UIEdgeInsets {
        guard #available(iOS 26.0, *), let webView = screen.visitableView.webView as? MspWebView else { return .zero }
        // A window over a card: the room is given already
        if let room = webView.roomUnderBars { return room }
        let room = webView.obscuredContentInsets
        self.cover = cover
        bars = [screen.navigationController?.navigationBar, screen.tabBarController?.tabBar].compactMap { $0 }
        holdingTheScroll(of: webView) {
            webView.roomUnderBars = room
            webView.obscuredContentInsets = .zero
        }
        bars.forEach {
            // A tap where the buttons were lands on the page's dark and closes the window
            $0.isUserInteractionEnabled = false
            $0.accessibilityElementsHidden = true
        }
        return room
    }

    func play(_ play: Play) {
        guard let cover else { return }
        let seconds = max(play.ms, 0) / 1000
        let shown = Self.shown(dark: play.to)
        let options: UIView.AnimationOptions = [play.curve == "linear" ? .curveLinear : .curveEaseOut, .beginFromCurrentState]
        animate(seconds, options) { self.topBar?.alpha = shown }
        switch Self.bottomBar(cover: cover, to: play.to, seconds: seconds) {
        case .gone: stop(bottomBar) { self.bottomBar?.alpha = 0 }
        case .withTop: animate(seconds, options) { self.bottomBar?.alpha = shown }
        case let .returns(delay, duration): animate(duration, [.curveLinear, .beginFromCurrentState], delay: delay) { self.bottomBar?.alpha = 1 }
        }
    }

    /// A finger pulls the card: as it comes, without a movement of our own
    func pulled(dark: Double) {
        guard isOpen else { return }
        stop(topBar) { self.topBar?.alpha = Self.shown(dark: dark) }
    }

    /// The window is gone, or the page with it: everything as before
    func end() {
        guard isOpen else { return }
        cover = nil
        bars.forEach { bar in
            stop(bar) { bar.alpha = 1 }
            bar.isUserInteractionEnabled = true
            bar.accessibilityElementsHidden = false
        }
        bars = []
        guard #available(iOS 26.0, *), let webView = screen.visitableView.webView as? MspWebView, let room = webView.roomUnderBars else { return }
        holdingTheScroll(of: webView) {
            webView.roomUnderBars = nil
            webView.obscuredContentInsets = room
        }
    }

    enum BottomBar: Equatable {
        case gone, withTop
        case returns(after: TimeInterval, in: TimeInterval)
    }

    /// Pure: a card comes over the bottom bar's place, so the bar goes in one step and returns when the card has left; under a
    /// question both bars do the same
    nonisolated static func bottomBar(cover: Cover, to dark: Double, seconds: TimeInterval) -> BottomBar {
        if cover == .question { return .withTop }
        if dark > 0 { return .gone }
        let back = min(bottomBarReturns, seconds)
        return .returns(after: seconds - back, in: back)
    }

    /// Pure: how visible the buttons are in a dark of 0 to 1
    nonisolated static func shown(dark: Double) -> CGFloat { CGFloat(1 - min(max(dark, 0), 1)) }

    private var topBar: UIView? { bars.first { $0 is UINavigationBar } }
    private var bottomBar: UIView? { bars.first { $0 is UITabBar } }

    private func animate(_ seconds: TimeInterval, _ options: UIView.AnimationOptions, delay: TimeInterval = 0, _ change: @escaping () -> Void) {
        guard seconds > 0 else { return change() }
        UIView.animate(withDuration: seconds, delay: delay, options: options, animations: change)
    }

    private func stop(_ bar: UIView?, _ change: () -> Void) {
        bar?.layer.removeAnimation(forKey: "opacity")
        UIView.performWithoutAnimation(change)
    }

    /// The page behind must not move by a pixel while its edges change
    private func holdingTheScroll(of webView: MspWebView, _ change: () -> Void) {
        let offset = webView.scrollView.contentOffset
        change()
        webView.safeAreaInsetsDidChange()
        if webView.scrollView.contentOffset != offset { webView.scrollView.contentOffset = offset }
    }
}
