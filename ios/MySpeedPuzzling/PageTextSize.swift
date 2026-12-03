import UIKit
import WebKit

/// The page text follows the player's text size (Settings → Display & Brightness → Text Size, Accessibility → Larger
/// Text) - docs/features/mobile-apps/rc-fixes.md. Before, Dynamic Type enlarged only the native bars; Android's WebView
/// follows the system font scale by itself (textZoom).
///
/// The same kind of scaling as Android: text only (`-webkit-text-size-adjust`, which WebKit on iOS honours as a
/// percentage), never a page zoom - a zoom shrinks the layout's width and pushes phones under the site's smallest
/// breakpoint. The percentage is the body text style's own step (17 pt at the default size), capped at Android's
/// largest font scale (200 %), so the accessibility sizes do not break the pages.
/// Every web view gets a style at document start (Bootstrap sets 100 % on <body>, so the rule targets body, !important),
/// kept on every Turbo visit; a change of the text size while the app runs updates every open web view.
@MainActor
enum PageTextSize {
    nonisolated static let maxPercent = 200
    nonisolated static let minPercent = 80
    nonisolated private static let marker = "/* msp-page-text-size */"
    private static let webViews = NSHashTable<WKWebView>.weakObjects()
    private static var observing = false

    /// The page text's percentage for a content size category: 100 at the default (Large)
    nonisolated static func percent(for category: UIContentSizeCategory) -> Int {
        let traits = UITraitCollection(preferredContentSizeCategory: category)
        let body = UIFontMetrics(forTextStyle: .body).scaledValue(for: 17, compatibleWith: traits)
        let percent = Int((body / 17 * 100).rounded())

        return min(max(percent, minPercent), maxPercent)
    }

    /// The script that sets (or, at 100 %, clears) the size - run at document start and again on a change
    nonisolated static func script(percent: Int) -> String {
        let css = percent == 100 ? "" : "html body { -webkit-text-size-adjust: \(percent)% !important; }"

        return """
        \(marker)
        (function () {
            window.mspPageTextSize = \(String(reflecting: css));
            if (!window.mspApplyPageTextSize) {
                window.mspApplyPageTextSize = function () {
                    var root = document.documentElement;
                    if (!root) return;
                    var style = document.getElementById('msp-page-text-size');
                    if (!style) {
                        style = document.createElement('style');
                        style.id = 'msp-page-text-size';
                        root.appendChild(style);
                    }
                    style.textContent = window.mspPageTextSize;
                };
                document.addEventListener('DOMContentLoaded', window.mspApplyPageTextSize);
                document.addEventListener('turbo:render', window.mspApplyPageTextSize);
                document.addEventListener('turbo:load', window.mspApplyPageTextSize);
            }
            window.mspApplyPageTextSize();
        })();
        """
    }

    /// Called for every web view the app makes (Hotwire.config.makeCustomWebView)
    static func install(on webView: WKWebView) {
        webViews.add(webView)
        setScript(on: webView.configuration.userContentController)
        observeChanges()
    }

    private static func setScript(on controller: WKUserContentController) {
        let others = controller.userScripts.filter { !$0.source.hasPrefix(marker) }
        controller.removeAllUserScripts()
        others.forEach(controller.addUserScript)
        controller.addUserScript(WKUserScript(
            source: script(percent: percent(for: UIApplication.shared.preferredContentSizeCategory)),
            injectionTime: .atDocumentStart,
            forMainFrameOnly: true
        ))
    }

    private static func observeChanges() {
        guard !observing else { return }
        observing = true

        NotificationCenter.default.addObserver(forName: UIContentSizeCategory.didChangeNotification, object: nil, queue: .main) { _ in
            MainActor.assumeIsolated {
                let source = script(percent: percent(for: UIApplication.shared.preferredContentSizeCategory))
                for webView in webViews.allObjects {
                    setScript(on: webView.configuration.userContentController)
                    webView.evaluateJavaScript(source)
                }
            }
        }
    }
}
