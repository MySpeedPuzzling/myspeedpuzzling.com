package com.myspeedpuzzling.app

import android.content.Context
import android.view.accessibility.AccessibilityManager
import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.LifecycleOwner
import androidx.webkit.ScriptHandler
import androidx.webkit.WebViewCompat
import androidx.webkit.WebViewFeature
import java.util.Collections
import java.util.WeakHashMap

/**
 * Tells our pages whether a screen reader is on (docs/features/mobile-apps/native-chrome.md "A screen reader is on"):
 * `window.mspScreenReader` is 'on' or 'off' before any script of the page runs, and `msp:screen-reader` is fired on the
 * document when it changes. It says something about a person's health: it stays in the page, never in a request, the user
 * agent, a log, a breadcrumb or a beacon.
 */
object ScreenReader {
    /** On the main thread only, like the web views themselves. Hotwire never says that it let one go: held weakly */
    private val pages: MutableSet<MspWebView> = Collections.newSetFromMap(WeakHashMap())

    /** TalkBack and its like explore by touch; the flag alone may outlive the service that set it */
    fun isOn(enabled: Boolean, touchExploration: Boolean): Boolean = enabled && touchExploration

    fun startScript(on: Boolean, origin: String): String = inOurPage(origin, value(on))

    fun changeScript(on: Boolean, origin: String): String =
        inOurPage(origin, value(on) + " document.dispatchEvent(new Event('msp:screen-reader'));")

    private fun value(on: Boolean) = "window.mspScreenReader = '${if (on) "on" else "off"}';"

    /** A frame inside a page, or whatever else the web view holds, learns nothing */
    private fun inOurPage(origin: String, lines: String) =
        "if (window === window.top && location.origin === '$origin') { $lines }"

    /** A new web view, before its first page */
    fun tell(page: MspWebView) {
        pages += page
        register(page, isOn(manager(page.context)))
    }

    /** Every web view hears of a change, on screen or not, as long as [owner] lives */
    fun follow(context: Context, owner: LifecycleOwner) {
        val manager = manager(context)
        val listener = AccessibilityManager.TouchExplorationStateChangeListener { tellAll(isOn(manager)) }
        manager.addTouchExplorationStateChangeListener(listener)
        // A restored activity made its web views before this: a change since then
        tellAll(isOn(manager))
        owner.lifecycle.addObserver(object : DefaultLifecycleObserver {
            override fun onDestroy(owner: LifecycleOwner) {
                manager.removeTouchExplorationStateChangeListener(listener)
            }
        })
    }

    private fun tellAll(on: Boolean) = pages.toList().forEach { page ->
        if (register(page, on)) page.evaluateJavascript(changeScript(on, BuildConfig.BASE_URL), null)
    }

    /** False when nothing is new, or the phone's WebView cannot do it */
    private fun register(page: MspWebView, on: Boolean): Boolean {
        if (!WebViewFeature.isFeatureSupported(WebViewFeature.DOCUMENT_START_SCRIPT)) return false
        if (page.toldScreenReader?.first == on) return false
        page.toldScreenReader?.second?.remove()
        val script = startScript(on, BuildConfig.BASE_URL)
        page.toldScreenReader = on to WebViewCompat.addDocumentStartJavaScript(page, script, setOf(BuildConfig.BASE_URL))
        return true
    }

    private fun manager(context: Context) = context.getSystemService(AccessibilityManager::class.java)

    private fun isOn(manager: AccessibilityManager) = isOn(manager.isEnabled, manager.isTouchExplorationEnabled)
}
