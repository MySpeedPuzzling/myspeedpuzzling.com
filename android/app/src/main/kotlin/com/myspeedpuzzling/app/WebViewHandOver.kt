package com.myspeedpuzzling.app

import android.util.Log
import android.view.ViewGroup
import android.webkit.WebView
import androidx.fragment.app.DialogFragment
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
 * has no parent - except in this case. Taken only from a page screen that is no longer started: a started screen, and a
 * sheet or dialog (it may simply not be started again yet when the app comes back from the background), keep it.
 */
object WebViewHandOver {
    private const val TAG = "WebViewHandOver"

    enum class Holder { NONE, SELF, STARTED_SCREEN, STOPPED_SCREEN, SHEET, UNKNOWN }

    /** Take it only from a stopped page screen: never from this one, a started one, a sheet, or a parent we cannot place */
    fun shouldTake(holder: Holder): Boolean = holder == Holder.STOPPED_SCREEN

    /** Before the screen's own onStart (Hotwire attaches the WebView and visits there) */
    fun takeIfHeldByStoppedScreen(screen: Fragment, webView: WebView) {
        val holder = holder(screen, webView)
        if (!shouldTake(holder)) return
        Log.w(TAG, "WebView taken over from a stopped screen")
        (webView.parent as? ViewGroup)?.removeView(webView)
    }

    /** Who holds the tab's WebView, seen from [screen] - also what a stuck-screen report says (StuckScreen) */
    fun holder(screen: Fragment, webView: WebView): Holder {
        val parent = webView.parent as? ViewGroup
        return when {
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
                    // A sheet over this page holds it: back from the background the page starts before the sheet, so
                    // "not started yet" says nothing there - the sheet keeps its page (review of #709)
                    owner is DialogFragment -> Holder.SHEET
                    owner.lifecycle.currentState.isAtLeast(Lifecycle.State.STARTED) -> Holder.STARTED_SCREEN
                    else -> Holder.STOPPED_SCREEN
                }
            }
        }
    }
}
