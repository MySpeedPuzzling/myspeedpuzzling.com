import UIKit
import WebKit

/// Which ended web processes a player noticed (docs/features/mobile-apps/crash-reporting.md)
enum WebProcessWatch {
    /// Only the page in a window of the active app. iOS ends the hidden tabs' and closed sheets' processes whenever it
    /// needs the memory, and every page's after hours in the background; Hotwire loads most of those again before they
    /// are seen, the rest load when they are shown (EndedPage).
    static func isInFront(inWindow: Bool, appState: UIApplication.State) -> Bool {
        inWindow && appState == .active
    }
}

/// A page whose web content process ended and that Hotwire 1.3.1 does not load again (native-chrome.md "A page iOS
/// ended"): white for as long as the player stays in the app. Hotwire reloads through its session's `topmostVisitable`,
/// which only a screen that appeared once has - a tab loaded in the background (TabPreload) and never opened has none. Nor
/// does opening it help: the tab has its page, so no visit starts that would notice the dead web view.
///
/// So a screen that appears with such a web view loads its page from the start. The web view knows (MspWebView.hasEnded,
/// until anything loads in it): no timer, nothing loads while the tab is hidden - iOS has just asked for that memory - and
/// one load per appearance, never a loop.
enum EndedPage {
    /// Pure (EndedPageTests). `showsError`: the error screen loads the page itself (Try again, ConnectionReturn)
    static func loads(hasEnded: Bool, showsError: Bool) -> Bool {
        hasEnded && !showsError
    }

    /// Who brings an ended page back
    enum Recovery: Equatable {
        /// Hotwire loads it again at once (in the background: on the return)
        case hotwire
        /// Nobody now, `loads` above once its screen is shown. iOS has just asked for the memory, and WebKit ends every page of
        /// the app together when its graphics process keeps dying: loading all tabs again at once is what it cannot take
        case whenShown
        /// It ended again right after it came back: the error screen with Try again (EndedPageLoop)
        case errorScreen
    }

    /// Pure (EndedPageTests). `inFront`: the page the player looks at; a page under a sheet is in the window, not in front.
    /// A system prompt over the app (inactive) is not the background: a page can die again and again under it
    static func recovery(inBackground: Bool, inWindow: Bool, inFront: Bool, endsAgainAndAgain: Bool) -> Recovery {
        guard !inBackground else { return .hotwire }
        guard inWindow else { return .whenShown }
        return inFront && endsAgainAndAgain ? .errorScreen : .hotwire
    }
}

/// A page in front that ends its own process every time it is drawn: Hotwire 1.3.1 loads it again without a limit, and the
/// player sees it start over every second or two (the Puzzled story on iPhones with 4 GB, 2026-12-17). Safari gives up at
/// the second time too. One web view's count (MspWebView); the error screen starts it again, so each Try again has one load
/// by itself left.
struct EndedPageLoop {
    static let window: TimeInterval = 30

    private var last: (path: String, at: Date)?

    /// The page in front ended: true when the same one did within `window` before
    mutating func ended(path: String, now: Date) -> Bool {
        defer { last = (path, now) }
        guard let last, last.path == path else { return false }
        let age = now.timeIntervalSince(last.at)
        return age >= 0 && age < Self.window
    }

    mutating func startAgain() {
        last = nil
    }
}

/// The web content process terminating, told to CrashReporting next to Hotwire's own recovery
/// (docs/features/mobile-apps/crash-reporting.md). Hotwire Native 1.3.1 hears it as the web view's navigation delegate
/// (`Session`, during a cold boot `ColdBootVisit`) and reloads the page itself, but it tells the app nothing. MspWebView
/// puts this proxy between WebKit and whichever delegate Hotwire sets: the termination is reported, then passed on when
/// Hotwire is the one to load the page again (EndedPage.Recovery); every other call goes straight to Hotwire's delegate. The web view's `navigationDelegate` still answers Hotwire's delegate
/// (ColdBootVisit checks `navigationDelegate === self` before it lets go).
final class NavigationDelegateProxy: NSObject, WKNavigationDelegate {
    /// Weak, as WebKit holds a navigation delegate
    private(set) weak var target: WKNavigationDelegate?
    /// Answers whether Hotwire hears it too and loads the page again (EndedPage.Recovery)
    private let onTerminate: (WKWebView) -> Bool
    private let onAnswer: (Answer) -> Void

    enum Answer {
        case redirect, page
    }

    init(target: WKNavigationDelegate, onAnswer: @escaping (Answer) -> Void = { _ in }, onTerminate: @escaping (WKWebView) -> Bool) {
        self.target = target
        self.onAnswer = onAnswer
        self.onTerminate = onTerminate
    }

    // The server answered (LoadLimit.swift AnswerClock): heard, then passed on
    func webView(_ webView: WKWebView, didReceiveServerRedirectForProvisionalNavigation navigation: WKNavigation!) {
        onAnswer(.redirect)
        target?.webView?(webView, didReceiveServerRedirectForProvisionalNavigation: navigation)
    }

    func webView(_ webView: WKWebView, didCommit navigation: WKNavigation!) {
        onAnswer(.page)
        target?.webView?(webView, didCommit: navigation)
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        guard onTerminate(webView) else { return }
        target?.webViewWebContentProcessDidTerminate?(webView)
    }

    // Everything else: as if WebKit talked to Hotwire's delegate itself. WebKit asks which methods the delegate has when
    // it is set (before any forwarding), so both answers come from the target.
    // The termination too only when the target handles it (Hotwire's Session): a delegate without it (ColdBootVisit,
    // during a cold boot) leaves the recovery to WebKit, which then reloads by itself - answering yes here would take
    // that away. Such a termination goes unreported.
    override func responds(to aSelector: Selector!) -> Bool {
        if aSelector == #selector(WKNavigationDelegate.webViewWebContentProcessDidTerminate(_:)) {
            return target?.responds(to: aSelector) ?? false
        }
        return super.responds(to: aSelector) || (target?.responds(to: aSelector) ?? false)
    }

    override func forwardingTarget(for aSelector: Selector!) -> Any? {
        if let target, target.responds(to: aSelector) {
            return target
        }
        return super.forwardingTarget(for: aSelector)
    }
}
