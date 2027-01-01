import UIKit

/// The glass top bar (Jan's F14, 2026-12-05 - docs/features/mobile-apps/native-chrome.md "Glass top bar"): on iOS 26+
/// a tab's screens run under the system's Liquid Glass navigation bar, as Apple's own apps do - the page starts below
/// the bar at rest and scrolls on under it, where the system's soft scroll edge effect takes it. Sheets keep their
/// page below the bar and their white top (TopBarAppearance.applySheet, #585 F4); iOS 17-18 keep the solid white bar
/// (TopBarAppearance.make).
///
/// How the web view is told about the bar (MspWebViewController.insetUnderGlassTopBar, measured on the simulator, iOS
/// 26.1 and 27.2 - the F14 mockups):
/// - the obscured top inset (`obscuredContentInsets.top`): WebKit's layout viewport begins at the bar's lower edge, so
///   `position: fixed` / `sticky` elements with `top: 0` (the compact bar, the events toolbar ...) dock right under
///   the bar. A solid strip docked there is what WebKit colour-extends into the area under the glass: bar and strip
///   read as one block;
/// - the scroll inset: the page's top sits below the bar at rest;
/// - `env(safe-area-inset-top)` net of the obscured part (MspWebView): iOS 26.1 counts the bar in it on top of a
///   viewport that already begins below it, 27.2 does not - the same quirk as the bottom inset (GlassTabBar).
///
/// One web view serves a whole stack (Hotwire): every screen sets these values when it gets the web view, 0 where it
/// does not run under the bar. One look per stack - a screen with the solid bar between glass ones would bring F3's
/// grey band back during Back (the mockup's variant 3).
///
/// Reverting to the solid bar everywhere: `isAvailable` returning false is the whole switch.
enum GlassTopBar {
    /// iOS 26+: the system's glass bar over the page
    static var isAvailable: Bool {
        if #available(iOS 26.0, *) { return true }
        return false
    }

    /// The edges a web screen runs under: the glass tab bar (GlassTabBar) and, on a tab's stack, the glass top bar. A
    /// sheet (path configuration `context: modal`) keeps its page below its bar
    static func extendedEdges(presented: Bool, glass: Bool = isAvailable) -> UIRectEdge {
        var edges = GlassTabBar.extendedEdges
        if glass && !presented {
            edges.insert(.top)
        }
        return edges
    }

    /// How far the bar (with the status bar above it) covers a screen from the top: the screen's top safe area when it
    /// runs under the bar, else nothing. nil = not known yet: a screen under the bar that is not laid out (or not on
    /// screen - a tab loaded in the background) has no safe area yet, and the web view keeps what it has meanwhile
    static func overlap(runsUnderBar: Bool, safeAreaTop: CGFloat) -> CGFloat? {
        guard runsUnderBar else { return 0 }
        let overlap = safeAreaTop.rounded()
        return overlap > 0 ? overlap : nil
    }

    /// The scroll inset to set: what the scroll view's own adjustment (`adjustedContentInset` minus `contentInset`)
    /// does not already count
    static func scrollInset(overlap: CGFloat, automatic: CGFloat) -> CGFloat {
        max(0, overlap - automatic)
    }

    /// A scroll position at the page's top (a point of slack for rounding): kept at the top when the inset changes
    static func isAtTop(offset: CGFloat, adjustedTop: CGFloat) -> Bool {
        offset <= -adjustedTop + 1
    }

    /// The top safe area the page sees (`env(safe-area-inset-top)`): what the bar does not already cover
    static func safeAreaTop(reported: CGFloat, obscured: CGFloat) -> CGFloat {
        max(0, reported - obscured)
    }

    /// Beside the tabs at the top of an iPad's window the page's words stood between our buttons and the tabs, readable through the
    /// system's soft edge. There the edge is Apple's firm one: the page is a pale, blurred trace, and a thin line ends the bar (ipad.md).
    /// The tabs at the bottom, a sheet and every iPhone keep the system's own. One web view serves a whole stack and the tabs move
    /// with the window, so every screen says it again; written only when it changes
    @available(iOS 26.0, *)
    @MainActor static func settleEdge(of scrollView: UIScrollView, runsUnderBar: Bool, tabsAtTop: Bool) {
        let isFirm = runsUnderBar && tabsAtTop
        guard (scrollView.topEdgeEffect.style == .hard) != isFirm else { return }
        scrollView.topEdgeEffect.style = isFirm ? .hard : .automatic
    }

    /// AppDelegate, before the first bar exists: today's solid white bar on every bar, so every bar that is not a tab's
    /// web screen keeps exactly its look - sheets (over it: TopBarAppearance.applySheet) and the full-screen search
    /// (SearchScreen: without it, its bar showed the black behind the modal). A screen under the glass bar sets the
    /// system's own look on its item (`apply(to:)`). A native screen pushed onto a tab's stack must do the same, or the
    /// stack mixes two looks (F3's grey band on Back)
    @MainActor static func applyAppearance() {
        TopBarAppearance.apply()
    }

    /// The system's own bar (iOS 26: Liquid Glass, the soft scroll edge effect), the same in every state
    static func make() -> UINavigationBarAppearance {
        let appearance = UINavigationBarAppearance()
        appearance.configureWithDefaultBackground()
        return appearance
    }

    /// AppDelegate `defaultViewController`: a screen that runs under the bar (`extendedEdges` with `.top`)
    @MainActor static func apply(to item: UINavigationItem) {
        let appearance = make()
        item.standardAppearance = appearance
        item.scrollEdgeAppearance = appearance
        item.compactAppearance = appearance
        item.compactScrollEdgeAppearance = appearance
    }
}
