package com.myspeedpuzzling.app

import android.view.View
import android.webkit.WebView

/**
 * Keeps the focused field above the keyboard in every WebView of the app - tab pages and sheets
 * (docs/features/mobile-apps/keyboard.md). Chromium is meant to scroll the focused field into view when the keyboard
 * shrinks the WebView, but in this edge-to-edge app it does not (walked on Android 16: a tab page in landscape left
 * the Puzzles search field under the keyboard, the sign-in sheet the password field). So whenever the WebView changes
 * its height while the keyboard is up, the page is asked to bring the focused field into view itself.
 */
object KeyboardFocus {
    /**
     * A focused text field that is out of view goes to the middle of what is left - of the page or of the scrolling box
     * it sits in (a web modal). A field taller than the room left (a long textarea) counts as in view while any part of
     * it shows - the caret is somewhere in it, and re-centring it would jump on every resize; out of view, its top
     * comes in. `scrollIntoView()` with the field's `scroll-margin-top` set aside for the moment: the auth pages keep
     * 6rem free above a field for the web's sticky header, which in landscape is most of the room left. `instant`, as
     * the site scrolls smoothly. The page learns its new size a moment after the view has it: so now, on that resize,
     * and once more a little later. One resize listener and one timer per page, whatever the number of calls.
     */
    const val SCROLL_FOCUSED_FIELD_INTO_VIEW =
        "(function(){var w=window,s=w.__mspKeyboardFocus||(w.__mspKeyboardFocus={});" +
            "function f(){var e=document.activeElement;" +
            "if(!e||!(e.isContentEditable||/^(INPUT|TEXTAREA|SELECT)$/.test(e.tagName)))return;" +
            "var r=e.getBoundingClientRect(),h=w.innerHeight,tall=r.height>h;" +
            "if(r.top>=0&&r.bottom<=h)return;" +
            "if(tall&&r.top<h&&r.bottom>0)return;" +
            "var m=e.style.scrollMarginTop;e.style.scrollMarginTop='0px';" +
            "e.scrollIntoView({block:tall?'start':'center',inline:'nearest',behavior:'instant'});" +
            "e.style.scrollMarginTop=m}" +
            "if(s.r)w.removeEventListener('resize',s.r);clearTimeout(s.t);" +
            "s.r=function(){w.removeEventListener('resize',s.r);s.r=null;f()};" +
            "f();w.addEventListener('resize',s.r);s.t=setTimeout(f,300)})()"

    /** After the last size change: the keyboard animates in (API 30+), so the WebView changes its height every frame */
    const val SETTLE_DELAY_MS = 120L

    /** Whether a new WebView height asks for the focused field: only a real change, only with the keyboard up */
    fun shouldScroll(keyboardVisible: Boolean, oldHeight: Int, newHeight: Int): Boolean =
        keyboardVisible && newHeight > 0 && newHeight != oldHeight

    /** Once per WebView (a tab's WebView moves between its screens, the listener stays with it) */
    fun attach(webView: WebView) {
        if (webView.getTag(R.id.msp_keyboard_focus) != null) return
        val settled = Settled(
            delayMs = SETTLE_DELAY_MS,
            post = { runnable, delay -> webView.postDelayed(runnable, delay) },
            cancel = { runnable -> webView.removeCallbacks(runnable) }
        ) {
            if (SheetScrollView.keyboardVisible(webView)) webView.evaluateJavascript(SCROLL_FOCUSED_FIELD_INTO_VIEW, null)
        }
        val listener = View.OnLayoutChangeListener { view, _, top, _, bottom, _, oldTop, _, oldBottom ->
            if (shouldScroll(SheetScrollView.keyboardVisible(view), oldBottom - oldTop, bottom - top)) settled.changed()
        }
        webView.addOnLayoutChangeListener(listener)
        webView.setTag(R.id.msp_keyboard_focus, listener)
    }

    /** One pending run, `delayMs` after the last change - every change moves it (JVM-tested with a fake clock) */
    class Settled(
        private val delayMs: Long,
        private val post: (Runnable, Long) -> Unit,
        private val cancel: (Runnable) -> Unit,
        action: () -> Unit
    ) {
        private val run = Runnable { action() }

        fun changed() {
            cancel(run)
            post(run, delayMs)
        }
    }
}
