package com.myspeedpuzzling.app

import android.content.Context
import android.view.accessibility.AccessibilityManager
import androidx.activity.ComponentActivity
import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.LifecycleOwner
import androidx.webkit.WebViewCompat
import androidx.webkit.WebViewFeature

/**
 * Tells our pages whether a screen reader is on (docs/features/mobile-apps/native-chrome.md "A screen reader is on"):
 * `window.mspScreenReader` is 'on' or 'off' before any script of the page runs, and `msp:screen-reader` is fired on the
 * document when it changes. It says something about a person's health: it stays in the page, never in a request, the user
 * agent, a log, a breadcrumb or a beacon.
 */
object ScreenReader {
    private val pages = ToldPages<MspWebView>(
        addScript = { page, on ->
            val script = startScript(on, BuildConfig.BASE_URL)
            WebViewCompat.addDocumentStartJavaScript(page, script, setOf(BuildConfig.BASE_URL))::remove
        },
        sayNow = { page, on -> page.evaluateJavascript(changeScript(on, BuildConfig.BASE_URL), null) },
        failed = ShellTrail::pageNotTold,
    )

    /** TalkBack and its like explore by touch; the flag alone may outlive the service that set it */
    fun isOn(enabled: Boolean, touchExploration: Boolean): Boolean = enabled && touchExploration

    fun startScript(on: Boolean, origin: String): String = inOurPage(origin, value(on))

    fun changeScript(on: Boolean, origin: String): String =
        inOurPage(origin, value(on) + " document.dispatchEvent(new Event('msp:screen-reader'));")

    private fun value(on: Boolean) = "window.mspScreenReader = '${if (on) "on" else "off"}';"

    /** A frame inside a page, or whatever else the web view holds, learns nothing */
    private fun inOurPage(origin: String, lines: String) =
        "if (window === window.top && location.origin === '$origin') { $lines }"

    /** A new web view, before its first page. Where the phone's WebView cannot do it: nothing, also later */
    fun tell(page: MspWebView) {
        if (!WebViewFeature.isFeatureSupported(WebViewFeature.DOCUMENT_START_SCRIPT)) return
        pages.made(page, isOn(manager(page.context)))
    }

    /** From [MspWebView.destroy]: one call more on a destroyed web view takes the app down (WebView 133) */
    fun letGo(page: MspWebView) = pages.gone { it === page }

    /** Every web view hears of a change, on screen or not, as long as [activity] lives */
    fun follow(activity: ComponentActivity) {
        val manager = manager(activity)
        val listener = AccessibilityManager.TouchExplorationStateChangeListener { pages.changed(isOn(manager)) }
        manager.addTouchExplorationStateChangeListener(listener)
        // A restored activity made its web views before this: a change since then
        pages.changed(isOn(manager))
        activity.lifecycle.addObserver(object : DefaultLifecycleObserver {
            override fun onDestroy(owner: LifecycleOwner) {
                manager.removeTouchExplorationStateChangeListener(listener)
                // Hotwire destroys each of them (NavigatorHost.onDestroy). Only this activity's: the next one may be there
                pages.gone { it.context === activity }
            }
        })
    }

    private fun manager(context: Context) = context.getSystemService(AccessibilityManager::class.java)

    private fun isOn(manager: AccessibilityManager) = isOn(manager.isEnabled, manager.isTouchExplorationEnabled)
}

/**
 * The web views alive, and what the next page of each is told. WebViewCompat promises that start scripts run in the order they
 * were added, so the newest one wins and nothing has to be removed: a switch costs one short line more at each page's start,
 * as long as the web view lives. On the main thread only, like the web views.
 */
class ToldPages<P : Any>(
    /** Gives back how to remove the script again */
    private val addScript: (P, Boolean) -> () -> Unit,
    private val sayNow: (P, Boolean) -> Unit,
    private val failed: () -> Unit,
) {
    private class Told(var on: Boolean? = null, val scripts: MutableList<() -> Unit> = mutableListOf())

    private val pages = mutableMapOf<P, Told>()

    fun made(page: P, on: Boolean) = add(page, pages.getOrPut(page) { Told() }, on)

    fun changed(on: Boolean) = pages.filterValues { it.on != on }.forEach { (page, told) ->
        add(page, told, on)
        sayNow(page, on)
    }

    fun gone(which: (P) -> Boolean) {
        pages.keys.removeAll(which)
    }

    private fun add(page: P, told: Told, on: Boolean) {
        val script = attempt { addScript(page, on) }
        told.on = if (script == null) null else on
        if (script != null) {
            told.scripts += script
        } else {
            // The older ones would go on saying 'off' to somebody who has it on: better nothing
            told.scripts.forEach { attempt(it) }
            told.scripts.clear()
        }
    }

    /** Telling a page never takes the app down */
    private fun <T> attempt(webkit: () -> T): T? = try {
        webkit()
    } catch (e: RuntimeException) {
        failed()
        null
    }
}
