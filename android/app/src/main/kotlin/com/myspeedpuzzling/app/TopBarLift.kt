package com.myspeedpuzzling.app

import android.animation.ValueAnimator
import android.graphics.drawable.ColorDrawable
import android.view.View
import android.webkit.WebView
import androidx.annotation.AttrRes
import androidx.core.animation.doOnEnd
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination

/**
 * The top bar's scroll state (Jan's F14, 2026-12-05 - docs/features/mobile-apps/native-chrome.md "Glass top bar"),
 * Material 3's top app bar lift: white with no line at rest, the site's light grey ($gray-200 #F3F5F9) once the page is
 * scrolled under it - the status bar strip too, the bar draws behind it (AppBarLayout `fitsSystemWindows`). A strip the
 * page docks under the bar takes the same grey (`html.native-top-bar-lift`, assets/styles/_native-app.scss), so they lift
 * as one block. Material's own `liftOnScroll` never fires for a WebView (no nested-scrolling child): the page's scroll
 * position drives it here.
 *
 * One WebView serves a whole stack (Hotwire): the screen that has it listens to it. A screen's bar starts white
 * whenever its view is created - a new page and Back alike (Hotwire recreates the earlier screen's view) - and follows
 * the page from there: the restored scroll position lifts it again at once (its scroll event, or `sync` once the visit
 * completed). Only under a sheet does a bar keep its state, its screen staying as it was.
 *
 * Sheets keep their bar. Reverting to the white bar with the hairline: MspWebFragment's four calls (`rest`, `attach`,
 * `detach`, `sync`).
 */
object TopBarLift {
    /** Material's lift colour animation (AppBarLayout: the short system animation) */
    const val DURATION_MS = 150L

    /** Pure (TopBarLiftTest): lifted as soon as the page is scrolled at all */
    fun isLifted(scrollY: Int): Boolean = scrollY > 0

    /** Pure (TopBarLiftTest): the page's white at rest, the site's $gray-200 when lifted (palette.xml) */
    @AttrRes
    fun colorNameFor(lifted: Boolean): Int = if (lifted) R.attr.mspBarLift else R.attr.mspPage

    /** The bar at rest, before its page scrolls: white, no line */
    fun rest(bar: View) {
        bar.foreground = null
        show(bar, lifted = false, animate = false)
    }

    /** onWebViewAttached: this screen's bar follows the WebView from now on */
    fun attach(bar: View, webView: WebView) {
        webView.setTag(R.id.msp_top_bar_lift_owner, bar)
        webView.setOnScrollChangeListener { _, _, scrollY, _, _ -> show(bar, isLifted(scrollY), animate = true) }
    }

    /** onVisitCompleted: the page's state once it is in place - a page that came back at its top without a scroll
     * (nothing scrolled the shared WebView in between) must not keep a lifted bar */
    fun sync(bar: View, webView: WebView) {
        if (webView.getTag(R.id.msp_top_bar_lift_owner) !== bar) return
        show(bar, isLifted(webView.scrollY), animate = true)
    }

    /** onWebViewDetached: stops following it - unless the next screen took it over already */
    fun detach(bar: View, webView: WebView) {
        if (webView.getTag(R.id.msp_top_bar_lift_owner) !== bar) return
        webView.setTag(R.id.msp_top_bar_lift_owner, null)
        webView.setOnScrollChangeListener(null)
    }

    private fun show(bar: View, lifted: Boolean, animate: Boolean) {
        val target = Palette.color(bar.context, colorNameFor(lifted))
        if (bar.getTag(R.id.msp_top_bar_lift_color) == target) return
        bar.setTag(R.id.msp_top_bar_lift_color, target)
        (bar.getTag(R.id.msp_top_bar_lift_animator) as? ValueAnimator)?.cancel()

        val from = (bar.background as? ColorDrawable)?.color ?: Palette.color(bar.context, R.attr.mspPage)
        if (!animate || from == target || !bar.isAttachedToWindow) {
            bar.setBackgroundColor(target)
            return
        }
        val animator = ValueAnimator.ofArgb(from, target).setDuration(DURATION_MS)
        animator.addUpdateListener { bar.setBackgroundColor(it.animatedValue as Int) }
        animator.doOnEnd { bar.setTag(R.id.msp_top_bar_lift_animator, null) }
        bar.setTag(R.id.msp_top_bar_lift_animator, animator)
        animator.start()
    }
}

/**
 * Only a name (`top-bar-lift`): the server tints a docked strip grey for a shell whose bar lifts (TopBarLift) - an older
 * build keeps its white bar with the hairline, and its strips white.
 */
class TopBarLiftCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "top-bar-lift"
    }
}
