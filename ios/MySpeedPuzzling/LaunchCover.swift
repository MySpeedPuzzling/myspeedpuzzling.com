import HotwireNative
import UIKit

/// Cold start (docs/features/mobile-apps/native-chrome.md "Night 2026-12-04", review R1-6): the launch screen stays until
/// the first page has drawn, instead of cutting to an empty white page with a grey spinner. A copy of Info.plist's
/// `UILaunchScreen` (LaunchBackground + LaunchMark, centred on the whole screen - `UIImageRespectsSafeAreaInsets` is
/// off) is laid over the window and cross-faded away on the first render, on an error screen, or after `maxWait` at the
/// latest (a slow network then sees Hotwire's own loading state). Reduce Motion: removed without the fade.
@MainActor
final class LaunchCover {
    nonisolated static let maxWait: TimeInterval = 2.5
    nonisolated static let fadeDuration: TimeInterval = 0.2
    /// The render callback comes before WebKit has painted the page: a beat more, so the fade never shows white
    nonisolated static let paintDelay: TimeInterval = 0.08

    private var cover: UIView?

    func show(in window: UIWindow) {
        guard cover == nil else { return }

        let cover = UIView(frame: window.bounds)
        cover.autoresizingMask = [.flexibleWidth, .flexibleHeight]
        cover.backgroundColor = UIColor(named: "LaunchBackground") ?? .systemBackground
        // VoiceOver reads the app under it (the tab bar is there already)
        cover.accessibilityElementsHidden = true
        cover.isUserInteractionEnabled = false

        let mark = UIImageView(image: UIImage(named: "LaunchMark"))
        mark.translatesAutoresizingMaskIntoConstraints = false
        cover.addSubview(mark)
        NSLayoutConstraint.activate([
            mark.centerXAnchor.constraint(equalTo: cover.centerXAnchor),
            mark.centerYAnchor.constraint(equalTo: cover.centerYAnchor),
        ])

        window.addSubview(cover)
        self.cover = cover

        DispatchQueue.main.asyncAfter(deadline: .now() + Self.maxWait) { [weak self] in
            self?.dismiss(after: 0)
        }
    }

    var isShown: Bool { cover != nil }

    /// Fades the cover out (once); `after` = the wait for WebKit to paint what it rendered
    func dismiss(after delay: TimeInterval = LaunchCover.paintDelay) {
        guard let cover else { return }
        self.cover = nil

        let remove = {
            if UIAccessibility.isReduceMotionEnabled {
                cover.removeFromSuperview()
                return
            }
            UIView.animate(withDuration: Self.fadeDuration, delay: 0, options: [.curveEaseOut, .beginFromCurrentState]) {
                cover.alpha = 0
            } completion: { _ in
                cover.removeFromSuperview()
            }
        }

        if delay > 0 {
            DispatchQueue.main.asyncAfter(deadline: .now() + delay, execute: remove)
        } else {
            remove()
        }
    }
}

/// After the first page has drawn, the tabs a player opens most load in the background, one after another - their first
/// tap then shows a page, not an empty screen with a spinner (R1-6). The Add tab stays lazy: its form should be fresh
/// when it is opened (today's date, the latest puzzles) and the add form is never loaded behind the player's back. A tab
/// the player opened meanwhile, or one a link/push already started, is left alone (`Navigator.start` needs an empty
/// stack). A tab it loads is marked as loaded hidden (`willLoad`): its page's reports do not count until a visit starts
/// there in front (TabStartOver.counts, #594).
///
/// Nothing loads while the tab bar presents a screen - the search screen, the ☰ or sign-in sheet (F19b): Hotwire's route
/// of a tab's first page dismisses whatever is presented over that tab's stack, and a hidden tab's navigation controller
/// reaches the screen the tab bar presents for the tab in front - a search opened within ~2 s of the launch closed by
/// itself. The load waits until the screen is gone, then goes on.
enum TabPreload {
    static let tabs = ["puzzles", "community", "profile"]
    /// After the first render: the page in front gets the network and the CPU first
    static let firstDelay: TimeInterval = 1.0
    static let spacing: TimeInterval = 0.6
    /// While a screen is presented: checked again this often
    static let presentedRecheck: TimeInterval = 0.5

    enum Step: Equatable {
        case load, skip, wait
    }

    /// One tab's turn: load it, leave it (already started - opened by the player, a link or a push), or wait - while the
    /// tab bar presents a screen (the route would close it) or the app is in the background (nothing loads there; the
    /// wait goes on once it is back in front - review of #626: a search open at launch, then Home pressed, dropped the
    /// preload for good)
    static func step(started: Bool, inBackground: Bool, presenting: Bool) -> Step {
        if started { return .skip }
        return presenting || inBackground ? .wait : .load
    }

    /// When the next turn comes: the next tab `spacing` after this one (loaded or left alone - as the fixed 1.0 / 1.6 /
    /// 2.2 s before; after a wait the tabs still come one by one, never all at once when a screen closes), the same tab
    /// again after `presentedRecheck` while it waits
    static func delay(after step: Step) -> TimeInterval {
        step == .wait ? presentedRecheck : spacing
    }

    /// One tab after the other, in `tabs` order, from `firstDelay` after the first render
    @MainActor static func start(in controller: HotwireTabBarController, willLoad: @escaping @MainActor (HotwireTab) -> Void = { _ in }) {
        DispatchQueue.main.asyncAfter(deadline: .now() + firstDelay) { [weak controller] in
            guard let controller else { return }
            turn(0, in: controller, willLoad: willLoad)
        }
    }

    @MainActor private static func turn(_ index: Int, in controller: HotwireTabBarController, willLoad: @escaping @MainActor (HotwireTab) -> Void) {
        guard tabs.indices.contains(index) else { return }
        guard let tab = HotwireTab.all.first(where: { $0.url.lastPathComponent == tabs[index] }),
              let navigator = controller.navigator(for: tab) else {
            turn(index + 1, in: controller, willLoad: willLoad)
            return
        }

        let step = step(
            started: !navigator.rootViewController.viewControllers.isEmpty || !navigator.modalRootViewController.viewControllers.isEmpty,
            inBackground: UIApplication.shared.applicationState == .background,
            presenting: controller.presentedViewController != nil
        )
        if step == .load {
            if navigator !== controller.activeNavigator { willLoad(tab) }
            navigator.start()
        }
        let next = step == .wait ? index : index + 1
        DispatchQueue.main.asyncAfter(deadline: .now() + delay(after: step)) { [weak controller] in
            guard let controller else { return }
            turn(next, in: controller, willLoad: willLoad)
        }
    }
}

extension MspWebViewController {
    /// Posted on every render of a page (`visitableDidRender`); SceneController takes the first one
    static let didRender = Notification.Name("MspWebViewControllerDidRender")
}
