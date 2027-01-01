import HotwireNative
import OSLog
import UIKit
import WebKit

/// Back shows a page that answers (docs/features/mobile-apps/native-chrome.md "Back after a deploy").
///
/// Hotwire Native iOS 1.3.1 (open upstream: #218, fix in PR #270) knows two pages during Back: the one being revealed,
/// whose visit runs and which holds the web view (`activeVisitable`), and the one being left, still the `topmostVisitable`
/// until the transition ends. When Turbo gives the running visit up - the answer names other `data-turbo-track="reload"`
/// files than the document (a deploy since it loaded, or a page with files of its own), or the site cannot be reached -
/// Hotwire reloads the **topmost** page: the one just left. The web view went with it and the revealed page stayed Hotwire's
/// screenshot for good: no tap, no scroll, the top bar's buttons dead (Jan's Me tab, 2026-12-13). Android reloads the
/// visit that runs.
///
/// The messages that lead there are caught before Hotwire (`TurboMessageHandler`, through FrameGuardedUserContentController).
/// Goes away with a Hotwire release that has #270 - `RevealedPageTests` pins the message names to the version in use.
@MainActor
enum RevealedPage {
    /// What to do with a message of Turbo's
    enum Move: Equatable {
        case pass
        /// Load the page being revealed in place of Hotwire's reload of the page being left
        case loadRevealed
        /// Hotwire asks the server first and then reloads the topmost page: told once that is the revealed one
        case holdUntilSettled
    }

    /// Hotwire's message handler (WebViewBridge) and the two messages that end in its `reload()`
    nonisolated static let handlerName = "turbo"
    nonisolated static let invalidated = "pageInvalidated"
    nonisolated static let unreachable = "visitRequestFailedWithNonHttpStatusCode"

    /// Pure (RevealedPageTests). `settled`: the page holding the web view is the topmost one, as outside a transition
    nonisolated static func move(message: String?, settled: Bool) -> Move {
        guard !settled else { return .pass }
        switch message {
        case invalidated: return .loadRevealed
        case unreachable: return .holdUntilSettled
        default: return .pass
        }
    }

    /// Set by SceneController
    static weak var tabBarController: HotwireTabBarController?

    /// The live session of a web view: Hotwire makes a new one when it recreates a web view, so it is looked up each time
    static func session(where matches: (Navigator) -> Session?) -> Session? {
        guard let tabBarController else { return nil }
        return HotwireTab.all.lazy.compactMap { tabBarController.navigator(for: $0) }.compactMap(matches).first
    }

    static func session(of webView: WKWebView) -> Session? {
        session { [$0.session, $0.modalSession].first { $0.webView === webView } }
    }

    static func session(of screen: UIViewController) -> Session? {
        guard let stack = screen.navigationController else { return nil }
        return session { navigator in
            if navigator.rootViewController === stack { return navigator.session }
            return navigator.modalRootViewController === stack ? navigator.modalSession : nil
        }
    }

    /// How a screen that appears again is held by Hotwire: the session it tells of its appearing starts its visit
    enum Hold: String {
        /// The session of its stack, which knows a page of its own
        case live
        /// That session has shown no page yet: Hotwire starts no visit for a page that appears
        case liveWithoutPage = "live without a page"
        /// Another session, or none any more: Hotwire replaced it after iOS ended the page (Navigator.recreateWebView)
        case replaced
    }

    static func hold(of screen: VisitableViewController) -> Hold? {
        guard let session = session(of: screen) else { return nil }
        guard screen.visitableDelegate === session else { return .replaced }
        return session.topmostVisitable == nil ? .liveWithoutPage : .live
    }

    /// How a `replaced` screen got the session of its stack again, and who loads its page
    enum Reattachment: String {
        /// Hotwire, as for any Back: the session knows the page being left
        case hotwireLoads = "replaced, re-attached"
        /// We do: no page of the new session has appeared yet, so Hotwire starts no visit for this one. The page over it was
        /// loaded anew in a hidden tab and went before anybody saw it (Me goes back to its menu before it is shown, MeTab)
        case appLoads = "replaced, re-attached, loaded by the app"
    }

    /// Pure (RevealedPageTests). Only a screen found `replaced` and without a web view: a page that is there is never loaded
    /// over, it may hold typed words
    nonisolated static func reattachment(hold: Hold?, hasWebView: Bool, sessionHasPage: Bool) -> Reattachment? {
        guard hold == .replaced, !hasWebView else { return nil }
        return sessionHasPage ? .hotwireLoads : .appLoads
    }

    /// Before Hotwire hears that `screen` appears. When iOS ended a stack's page while the app was away, Hotwire makes a new
    /// session and gives it only the top screen (Navigator.recreateWebView, 1.3.1). The screens below keep the old one: no
    /// visit started when they were shown, and LostPage loaded them only after its `delay`.
    static func reattach(_ screen: VisitableViewController, hold: Hold?) -> Reattachment? {
        guard let session = session(of: screen) else { return nil }
        return reattach(screen, to: session, hold: hold)
    }

    static func reattach(_ screen: VisitableViewController, to session: Session, hold: Hold?) -> Reattachment? {
        let way = reattachment(hold: hold, hasWebView: screen.visitableView.webView != nil, sessionHasPage: session.topmostVisitable != nil)
        guard let way else { return nil }
        screen.visitableDelegate = session
        // Hotwire's word from the last time this screen was shown by its tab; a pop to the first screen leaves it, and with it
        // neither appearing is told to the session
        if screen.appearReason == .tabSelected { screen.appearReason = .revealedByPop }
        if way == .appLoads { session.visit(screen, action: .restore) }
        return way
    }

    static func isSettled(_ session: Session) -> Bool {
        guard let active = session.activeVisitable, let topmost = session.topmostVisitable else { return true }
        return active === topmost
    }
}

/// Between Turbo's messages and Hotwire's handler
final class TurboMessageHandler: NSObject, WKScriptMessageHandler {
    private let wrapped: WKScriptMessageHandler
    /// A held message goes on after this at the latest (a swipe back held by the finger) - LostPage covers the rest
    private static let holdStep: TimeInterval = 0.1
    private static let holdSteps = 100

    init(wrapping handler: WKScriptMessageHandler) {
        wrapped = handler
    }

    func userContentController(_ userContentController: WKUserContentController, didReceive message: WKScriptMessage) {
        MainActor.assumeIsolated { receive(message, in: userContentController, held: 0) }
    }

    @MainActor private func receive(_ message: WKScriptMessage, in controller: WKUserContentController, held: Int) {
        let name = (message.body as? [String: Any])?["name"] as? String
        guard name == RevealedPage.invalidated || name == RevealedPage.unreachable,
              let webView = message.webView, let session = RevealedPage.session(of: webView) else {
            return wrapped.userContentController(controller, didReceive: message)
        }

        switch RevealedPage.move(message: name, settled: RevealedPage.isSettled(session)) {
        case .loadRevealed:
            guard let revealed = session.activeVisitable else { break }
            CrashReporting.breadcrumb("visit", "page invalidated during Back: the revealed page loads")
            session.visit(revealed, reload: true)
            return
        case .holdUntilSettled where held < Self.holdSteps:
            DispatchQueue.main.asyncAfter(deadline: .now() + Self.holdStep) { [self] in
                receive(message, in: controller, held: held + 1)
            }
            return
        case .holdUntilSettled, .pass:
            break
        }
        wrapped.userContentController(controller, didReceive: message)
    }
}

/// The safety net under every way a screen could lose its page: a web screen in front without the tab's web view is only
/// a picture - nothing on it ever answers and no tab switch brings it back (Hotwire does nothing for a page merely shown
/// again). It loads its page itself after `delay` and one warning goes to Sentry ("Screen lost its page") - that
/// report means a cause RevealedPage does not know.
///
/// Asked only when it can happen - a screen appeared, or the web view left it - and again every `delay` while the web view
/// is missing, so a healthy screen costs nothing.
@MainActor
final class LostPage {
    /// Also in builds without reports, so a walk sees it: `simctl spawn <udid> log stream --predicate 'category == "LostPage"'`
    nonisolated static let logger = Logger(subsystem: "com.myspeedpuzzling.app", category: "LostPage")

    enum Verdict: Equatable { case fine, wait, load }

    nonisolated static let delay: TimeInterval = 1.5
    /// Loads in a row that did not bring the page back; a rendered page starts the count again
    nonisolated static let maxLoads = 3

    /// Pure (RevealedPageTests). `inFront`: the top of the stack shown, no sheet over it; `moving`: a push, pop or swipe runs
    nonisolated static func verdict(hasWebView: Bool, inWindow: Bool, inFront: Bool, moving: Bool, showsError: Bool, loads: Int) -> Verdict {
        guard !hasWebView, inWindow, !showsError, loads < maxLoads else { return .fine }
        return inFront && !moving ? .load : .wait
    }

    private var pending = false
    private var loads = 0
    private let verdict: (_ loads: Int) -> Verdict
    private let load: () -> Void

    init(verdict: @escaping (_ loads: Int) -> Verdict, load: @escaping () -> Void) {
        self.verdict = verdict
        self.load = load
    }

    func rendered() {
        loads = 0
    }

    func check() {
        guard !pending else { return }
        pending = true
        DispatchQueue.main.asyncAfter(deadline: .now() + Self.delay) { [weak self] in
            guard let self else { return }
            pending = false
            switch verdict(loads) {
            case .fine: return
            case .wait: break
            case .load:
                loads += 1
                load()
            }
            check()
        }
    }
}
