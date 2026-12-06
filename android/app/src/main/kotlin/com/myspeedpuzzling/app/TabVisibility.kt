package com.myspeedpuzzling.app

import android.webkit.WebView
import java.util.WeakHashMap

/**
 * The page of a hidden tab is `hidden` to itself, as on iOS (docs/features/mobile-apps/native-chrome.md "Fresh when shown
 * again", Jan's F17). Each tab keeps its own WebView and Hotwire only hides the tab's container, which the WebView does
 * not see: every tab's page stayed `visible`, a tab switch fired no `visibilitychange`, so a page shown again could not
 * bring itself up to date (native_page_refresh.js) - a banner of an e-mail verified meanwhile stayed on every tab.
 *
 * A hidden tab's WebView is paused ([WebView.onPause]: the page turns `hidden`, its JavaScript and timers keep running,
 * a load goes on - Hotwire's and Turbo's render callbacks do not wait for a frame on a hidden page), the tab in front's
 * is resumed. MainActivity applies it on every tab switch, after a hidden preload and at every visit's start (a new
 * session's WebView, a tab started over).
 */
object TabVisibility {
    enum class Step { PAUSE, RESUME }

    private val paused = WeakHashMap<WebView, Boolean>()

    /** What a WebView needs: paused while its tab is hidden, resumed when it is in front - nothing when it already is */
    fun step(isPaused: Boolean, shown: Boolean): Step? = when {
        shown && isPaused -> Step.RESUME
        !shown && !isPaused -> Step.PAUSE
        else -> null
    }

    fun apply(webView: WebView, shown: Boolean) {
        when (step(isPaused = paused[webView] == true, shown = shown)) {
            Step.PAUSE -> {
                webView.onPause()
                paused[webView] = true
            }
            Step.RESUME -> {
                webView.onResume()
                paused[webView] = false
            }
            null -> Unit
        }
    }
}
