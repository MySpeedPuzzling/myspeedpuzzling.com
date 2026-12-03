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
     * A focused text field that is not fully visible goes to the middle. By hand, not `scrollIntoView()`: that keeps a
     * field's `scroll-margin-top` free above it (the auth pages keep 6rem for the web's sticky header), which in
     * landscape is most of the room left. The page learns its new size a moment after the view has it: so now, on that
     * resize, and once more a little later.
     */
    const val SCROLL_FOCUSED_FIELD_INTO_VIEW =
        "(function(){function f(){var e=document.activeElement;" +
            "if(!e||!(e.isContentEditable||/^(INPUT|TEXTAREA|SELECT)$/.test(e.tagName)))return;" +
            "var r=e.getBoundingClientRect(),h=window.innerHeight;" +
            "if(r.top>=0&&r.bottom<=h)return;" +
            "window.scrollBy({top:r.top-Math.max(0,(h-r.height)/2),behavior:'instant'})}" +
            "f();window.addEventListener('resize',f,{once:true});setTimeout(f,300)})()"

    /** Whether a new WebView height asks for the focused field: only a real change, only with the keyboard up */
    fun shouldScroll(keyboardVisible: Boolean, oldHeight: Int, newHeight: Int): Boolean =
        keyboardVisible && newHeight > 0 && newHeight != oldHeight

    /** Once per WebView (a tab's WebView moves between its screens, the listener stays with it) */
    fun attach(webView: WebView) {
        if (webView.getTag(R.id.msp_keyboard_focus) != null) return
        val listener = View.OnLayoutChangeListener { view, _, top, _, bottom, _, oldTop, _, oldBottom ->
            if (shouldScroll(SheetScrollView.keyboardVisible(view), oldBottom - oldTop, bottom - top)) {
                view.post { (view as WebView).evaluateJavascript(SCROLL_FOCUSED_FIELD_INTO_VIEW, null) }
            }
        }
        webView.addOnLayoutChangeListener(listener)
        webView.setTag(R.id.msp_keyboard_focus, listener)
    }
}
