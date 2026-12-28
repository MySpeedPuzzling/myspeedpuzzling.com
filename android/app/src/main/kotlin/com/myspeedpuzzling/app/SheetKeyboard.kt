package com.myspeedpuzzling.app

/**
 * The keyboard in a modal sheet (the sign-in funnel, `hotwire://fragment/web/modal/sheet`;
 * docs/features/mobile-apps/keyboard.md). Pure decisions, JVM-tested; the views are SheetScrollView and
 * MspWebBottomSheetFragment.
 *
 * Hotwire puts the sheet's WebView into a NestedScrollView at its content height (the sheet sizes itself to the page
 * and is dragged down by its content). When the keyboard shrinks the sheet, the WebView keeps that height and the
 * scroll view only clips it: Chromium sees no resize, so it never scrolls the focused field into view, and the scroll
 * view does not know where the field is. While the keyboard is up, the WebView is therefore sized to the visible part,
 * as on a tab page, and KeyboardFocus scrolls the focused field into view in it.
 */
object SheetKeyboard {
    /** Below this height (dp) of web content with the keyboard up, the sheet's top bar steps aside: a phone in landscape */
    const val MIN_CONTENT_HEIGHT_DP = 160f

    /**
     * Whether the WebView is measured to the visible height of its scroll container instead of its content height:
     * only while the keyboard is up or the page has a window open over itself, and the container has a bounded height.
     */
    fun fitWebViewToViewport(keyboardVisible: Boolean, windowIsOver: Boolean, heightBounded: Boolean, availableHeightPx: Int): Boolean =
        (keyboardVisible || windowIsOver) && heightBounded && availableHeightPx > 0

    /**
     * Whether the sheet's top bar (close button + title) shows. In landscape on a phone the keyboard leaves about
     * 150 dp; the status bar and the top bar took all but ~35 dp of it, less than one input field. So with the keyboard
     * up and too little room for the page, the bar hides; it comes back when the keyboard goes down (never while it is
     * up, or hiding it would grow the room again and the bar would flicker).
     */
    fun topBarVisible(barVisible: Boolean, keyboardVisible: Boolean, contentHeightDp: Float): Boolean = when {
        !keyboardVisible -> true
        barVisible && contentHeightDp > 0f && contentHeightDp < MIN_CONTENT_HEIGHT_DP -> false
        else -> barVisible
    }
}
