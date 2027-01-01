import HotwireNative
import UIKit

/// Bridge component "leave-guard" (docs/features/mobile-apps/native-chrome.md "Back over unsaved text", web:
/// native_leave_guard_controller.js, Android's twin LeaveGuardComponent.kt): Back asks before typed text is lost.
///
/// The page reports `change {held}`. Only while it is held, the bar's Back and the swipe from the edge ask the page instead
/// of leaving: the reply to `change` makes it say `asked` at once and open its own "Leave without saving?", and `leave`
/// comes when the player chose to. The bar's Back keeps its look and place (`backAction`).
/// The first page of a sheet or a full-screen window has no Back: there the ✕ and pulling the sheet down ask (1.6.0).
///
/// Never a dead Back: a page that does not answer in time (its process ended, it hangs) is left as if nothing were held.
final class LeaveGuardComponent: BridgeComponent {
    override class var name: String { "leave-guard" }

    @MainActor private var state = LeaveGuardState()
    @MainActor private var edgeSwipe: UIScreenEdgePanGestureRecognizer?
    /// What was changed, to give it back also once the screen is out of its stack (a second tap on Me pops it first)
    @MainActor private weak var heldStack: UINavigationController?
    @MainActor private weak var heldBelow: UINavigationItem?
    /// A window, a card or a photo lies over the page (1.5.0, the page's word)
    @MainActor private var covered = false
    @MainActor private weak var deafScrollView: UIScrollView?

    override func onReceive(message: Message) {
        let change: ChangeData? = message.data()
        let held = change?.held ?? false
        let covered = change?.covered ?? false
        Task { @MainActor in
            switch message.event {
            case "change":
                self.state.held = held
                self.covered = covered
                // The page is there and speaks: a question still waiting belongs to a page that went away
                self.state.answered()
                self.apply()
            case "asked":
                self.state.answered()
            case "leave":
                self.leave()
            default:
                break
            }
        }
    }

    override func onViewDidAppear() {
        Task { @MainActor in self.apply() }
    }

    /// Another page or tab comes, or the screen goes another way than Back (a second tap on Me): the stack's swipe and
    /// the Back item of the screen below are theirs again; onViewDidAppear holds them anew
    override func onViewWillDisappear() {
        Task { @MainActor in
            self.holdSwipe(false)
            self.holdBelow(false)
            self.keepPlace(false)
            self.holdClose(false)
        }
    }

    @MainActor private var screen: UIViewController? { delegate?.destination as? UIViewController }

    @MainActor private func apply() {
        guard let screen, let stack = screen.navigationController else { return }
        if stack.topViewController === screen, screen.viewIfLoaded?.window != nil {
            keepPlace(covered)
        }
        let way = LeaveGuardState.way(screens: stack.viewControllers.count, isPresented: stack.presentingViewController != nil)
        let holds = state.held && way == .back
        holdClose(state.held && way == .close)
        if holds != (screen.navigationItem.backAction != nil) {
            screen.navigationItem.backAction = holds ? UIAction { [weak self] _ in self?.ask() } : nil
        }
        holdBelow(holds)
        // A screen under another one, or of a hidden tab, leaves the stack's gestures to the one in front
        if stack.topViewController === screen, screen.viewIfLoaded?.window != nil {
            holdSwipe(holds)
        }
    }

    @MainActor private func holdClose(_ holds: Bool) {
        (screen as? MspWebViewController)?.holdClose(holds ? { [weak self] in self?.ask() } : nil)
    }

    /// A long press on Back opens the menu of the screens below, and choosing one pops past backAction (walked
    /// 2026-12-17): the Back item comes from the screen below, so that one gets an item without the menu while held
    @MainActor private func holdBelow(_ holds: Bool) {
        if !holds {
            if heldBelow?.backBarButtonItem is BackWithoutMenu {
                heldBelow?.backBarButtonItem = nil
            }
            heldBelow = nil
            return
        }
        guard let screen, let stack = screen.navigationController,
              let index = stack.viewControllers.firstIndex(of: screen), index > 0 else { return }
        let below = stack.viewControllers[index - 1].navigationItem
        if !(below.backBarButtonItem is BackWithoutMenu) {
            below.backBarButtonItem = BackWithoutMenu()
        }
        heldBelow = below
    }

    /// A tap on the top bar or the clock scrolls the page to its top, also under an open card: the place in the list was lost.
    /// The stack's screens share the web view, so it listens again as soon as this one goes
    @MainActor private func keepPlace(_ keeps: Bool) {
        if !keeps {
            deafScrollView?.scrollsToTop = true
            deafScrollView = nil
            return
        }
        guard deafScrollView == nil, let scrollView = (screen as? Visitable)?.visitableView.webView?.scrollView, scrollView.scrollsToTop else { return }
        scrollView.scrollsToTop = false
        deafScrollView = scrollView
    }

    /// The stack's own swipe would take the page along before it can ask; ours only asks
    @MainActor private func holdSwipe(_ holds: Bool) {
        if let stack = holds ? screen?.navigationController : heldStack {
            stack.interactivePopGestureRecognizer?.isEnabled = !holds
            if #available(iOS 26.0, *) {
                stack.interactiveContentPopGestureRecognizer?.isEnabled = !holds
            }
        }
        heldStack = holds ? screen?.navigationController : nil
        guard let screen else { return }
        if holds, edgeSwipe == nil {
            let swipe = UIScreenEdgePanGestureRecognizer(target: self, action: #selector(swiped))
            swipe.edges = .left
            screen.view.addGestureRecognizer(swipe)
            edgeSwipe = swipe
        } else if !holds, let swipe = edgeSwipe {
            swipe.view?.removeGestureRecognizer(swipe)
            edgeSwipe = nil
        }
    }

    @MainActor @objc private func swiped(_ swipe: UIScreenEdgePanGestureRecognizer) {
        if swipe.state == .began { ask() }
    }

    @MainActor private func ask() {
        guard let question = state.ask() else { return }
        reply(to: "change")
        DispatchQueue.main.asyncAfter(deadline: .now() + LeaveGuardState.patience) { [weak self] in
            // Cleared in any case: a question left waiting would swallow every later Back
            guard let self, self.state.giveUp(question) else { return }
            CrashReporting.breadcrumb("back", "leave guard not answered")
            self.leave()
        }
    }

    @MainActor private func leave() {
        state.answered()
        // Another screen stands over it: the text stays guarded
        guard let screen, let stack = screen.navigationController, stack.topViewController === screen,
              stack.presentedViewController == nil else { return }
        let way = LeaveGuardState.way(screens: stack.viewControllers.count, isPresented: stack.presentingViewController != nil)
        state = LeaveGuardState()
        covered = false
        apply()
        if way == .close {
            stack.dismiss(animated: true)
        } else {
            stack.popViewController(animated: true)
        }
    }

    /// The Back item without the long-press menu of the screens below
    private final class BackWithoutMenu: UIBarButtonItem {
        override var menu: UIMenu? {
            get { nil }
            set {}
        }
    }

    private struct ChangeData: Decodable {
        let held: Bool?
        let covered: Bool?
    }
}

/// The decisions of LeaveGuardComponent, without UIKit (LeaveGuardTests; Android: LeaveGuard)
struct LeaveGuardState {
    /// How long Back waits for the page to say that it asks. Longer than a busy page needs: giving up loses the text
    static let patience: TimeInterval = 1

    /// How this screen is left: Back, or the ✕ of a sheet's first page. nil: a tab's first page, nothing leaves it
    enum Way { case back, close }

    static func way(screens: Int, isPresented: Bool) -> Way? {
        if screens > 1 { return .back }
        return isPresented ? .close : nil
    }

    var held = false
    private var questions = 0
    private var waiting: Int?

    /// Back was used: the number of the question to send, nil while one waits for its answer or nothing is held
    mutating func ask() -> Int? {
        guard held, waiting == nil else { return nil }
        questions += 1
        waiting = questions
        return questions
    }

    mutating func answered() {
        waiting = nil
    }

    func isUnanswered(_ question: Int) -> Bool {
        held && waiting == question
    }

    /// The patience ran out: the question no longer waits; true = leave, the text is still held and nobody answered
    mutating func giveUp(_ question: Int) -> Bool {
        guard waiting == question else { return false }
        waiting = nil
        return held
    }
}
