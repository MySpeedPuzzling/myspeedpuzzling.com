package com.myspeedpuzzling.app

import android.util.Log
import android.view.ViewGroup
import android.webkit.WebView
import androidx.fragment.app.Fragment
import androidx.fragment.app.FragmentManager
import androidx.lifecycle.Lifecycle

/**
 * A web screen that starts while its tab's WebView still sits in a stopped screen takes it over
 * (docs/features/mobile-apps/keyboard.md §2, "Related").
 *
 * Seen after Android ended the app in the background (after activity recreations): the activity restores a hidden tab's
 * page screen without a navigation graph. When the tab is selected, Hotwire builds its graph and adds the start screen,
 * but the restored screen still holds the tab's shared WebView. Hotwire's `HotwireView.attachWebView` then answers "not
 * attached" (`webView.parent != null`) and the new screen never visits: a blank tab that never loads.
 *
 * Hotwire itself detaches the WebView before every navigation (push, pop, sheet), so at a new screen's onStart the WebView
 * has no parent - except in this case. Taken only from a screen that is no longer started: a screen still in front (its
 * own tab, a page under a sheet) keeps it.
 */
object WebViewHandOver {
    private const val TAG = "WebViewHandOver"

    enum class Holder { NONE, SELF, STARTED_SCREEN, STOPPED_SCREEN, UNKNOWN }

    /** Take it only from a stopped screen: never from this one, a started one, or a parent we cannot place */
    fun shouldTake(holder: Holder): Boolean = holder == Holder.STOPPED_SCREEN

    /** Before the screen's own onStart (Hotwire attaches the WebView and visits there) */
    fun takeIfHeldByStoppedScreen(screen: Fragment, webView: WebView) {
        val parent = webView.parent as? ViewGroup
        val holder = when {
            parent == null -> Holder.NONE
            else -> {
                val owner = try {
                    FragmentManager.findFragment<Fragment>(parent)
                } catch (e: IllegalStateException) {
                    null
                }
                when {
                    owner == null -> Holder.UNKNOWN
                    owner === screen -> Holder.SELF
                    owner.lifecycle.currentState.isAtLeast(Lifecycle.State.STARTED) -> Holder.STARTED_SCREEN
                    else -> Holder.STOPPED_SCREEN
                }
            }
        }
        if (!shouldTake(holder)) return
        Log.w(TAG, "WebView taken over from a stopped screen")
        parent?.removeView(webView)
    }
}
