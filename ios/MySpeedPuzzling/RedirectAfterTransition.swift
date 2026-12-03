import HotwireNative
import UIKit

/// A redirect that lands while the stack is still moving waits for the move to end (docs/features/mobile-apps/rc-fixes.md,
/// RC known issue #7). A page opened from the menu sheet is pushed while the sheet is dismissed; when its URL redirects
/// (the Stopwatch → the running stopwatch), Turbo proposes the final URL as a `replace` within a few hundred ms. Routed
/// during the push, Hotwire's replace read the stack from before the push and swapped out the tab's own first page: the
/// redirected page became the tab's root, with neither Back nor the logo. After the transition the replace swaps only
/// the pushed page, as it should.
@MainActor
enum RedirectAfterTransition {
    /// True when the proposal was deferred (the caller rejects it now; it is routed again once the stack stands still)
    static func deferIfMoving(_ proposal: VisitProposal, on navigator: Navigator) -> Bool {
        guard proposal.options.action == .replace, proposal.options.response?.redirected == true else { return false }

        let root = navigator.rootViewController
        guard let transition = root.transitionCoordinator ?? root.presentedViewController?.transitionCoordinator else { return false }

        let queued = transition.animate(alongsideTransition: nil) { _ in
            DispatchQueue.main.async { navigator.route(proposal) }
        }
        // Not queued (no animation to wait for): the completion never runs - route on the next turn instead of dropping it
        if !queued {
            DispatchQueue.main.async { navigator.route(proposal) }
        }

        return true
    }
}
