import UIKit
import WebKit

/// Which ended web processes a player noticed (docs/features/mobile-apps/crash-reporting.md)
enum WebProcessWatch {
    /// Only the page in a window of the active app. iOS ends the hidden tabs' and closed sheets' processes whenever it
    /// needs the memory, and every page's after hours in the background; Hotwire loads those again before they are seen.
    static func isInFront(inWindow: Bool, appState: UIApplication.State) -> Bool {
        inWindow && appState == .active
    }
}

/// The web content process terminating, told to CrashReporting next to Hotwire's own recovery
/// (docs/features/mobile-apps/crash-reporting.md). Hotwire Native 1.3.1 hears it as the web view's navigation delegate
/// (`Session`, during a cold boot `ColdBootVisit`) and reloads the page itself, but it tells the app nothing. MspWebView
/// puts this proxy between WebKit and whichever delegate Hotwire sets: the termination is reported, then passed on; every
/// other call goes straight to Hotwire's delegate. The web view's `navigationDelegate` still answers Hotwire's delegate
/// (ColdBootVisit checks `navigationDelegate === self` before it lets go).
final class NavigationDelegateProxy: NSObject, WKNavigationDelegate {
    /// Weak, as WebKit holds a navigation delegate
    private(set) weak var target: WKNavigationDelegate?
    private let onTerminate: (WKWebView) -> Void

    init(target: WKNavigationDelegate, onTerminate: @escaping (WKWebView) -> Void) {
        self.target = target
        self.onTerminate = onTerminate
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        onTerminate(webView)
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
