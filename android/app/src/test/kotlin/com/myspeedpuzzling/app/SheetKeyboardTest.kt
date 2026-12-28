package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class SheetKeyboardTest {
    @Test
    fun theWebViewFitsTheSheetOnlyWhileTheKeyboardIsUp() {
        assertTrue(SheetKeyboard.fitWebViewToViewport(keyboardVisible = true, windowIsOver = false, heightBounded = true, availableHeightPx = 320))
        // Keyboard down: content height as Hotwire has it (the sheet sizes itself to the page, drag by content)
        assertFalse(SheetKeyboard.fitWebViewToViewport(keyboardVisible = false, windowIsOver = false, heightBounded = true, availableHeightPx = 320))
        // A measure pass without a bound or without room says nothing about the visible height
        assertFalse(SheetKeyboard.fitWebViewToViewport(keyboardVisible = true, windowIsOver = false, heightBounded = false, availableHeightPx = 0))
        assertFalse(SheetKeyboard.fitWebViewToViewport(keyboardVisible = true, windowIsOver = false, heightBounded = true, availableHeightPx = 0))
    }

    @Test
    fun theWebViewFitsTheSheetWhileAWindowIsOverThePage() {
        assertTrue(SheetKeyboard.fitWebViewToViewport(keyboardVisible = false, windowIsOver = true, heightBounded = true, availableHeightPx = 700))
        assertFalse(SheetKeyboard.fitWebViewToViewport(keyboardVisible = false, windowIsOver = true, heightBounded = false, availableHeightPx = 0))
    }

    @Test
    fun theTopBarStepsAsideOnlyWhenTheKeyboardLeavesTooLittleRoom() {
        // Phone in landscape (Pixel 8 emulator): 34 dp of page left under the bar
        assertFalse(SheetKeyboard.topBarVisible(barVisible = true, keyboardVisible = true, contentHeightDp = 34f))
        // Phone in portrait: 462 dp left - the bar stays
        assertTrue(SheetKeyboard.topBarVisible(barVisible = true, keyboardVisible = true, contentHeightDp = 462f))
        // Not laid out yet: no decision
        assertTrue(SheetKeyboard.topBarVisible(barVisible = true, keyboardVisible = true, contentHeightDp = 0f))
    }

    @Test
    fun theHiddenBarComesBackOnlyWithTheKeyboardDown() {
        // Hiding the bar grows the room past the limit - it must not come back while the keyboard is up (flicker)
        assertFalse(SheetKeyboard.topBarVisible(barVisible = false, keyboardVisible = true, contentHeightDp = 122f * 2.625f))
        assertTrue(SheetKeyboard.topBarVisible(barVisible = false, keyboardVisible = false, contentHeightDp = 34f))
    }

    @Test
    fun theFocusedFieldIsAskedForOnlyWhenTheKeyboardChangesTheSize() {
        assertTrue(KeyboardFocus.shouldScroll(keyboardVisible = true, oldHeight = 775, newHeight = 320))
        assertFalse(KeyboardFocus.shouldScroll(keyboardVisible = true, oldHeight = 320, newHeight = 320))
        assertFalse(KeyboardFocus.shouldScroll(keyboardVisible = false, oldHeight = 320, newHeight = 775))
        assertFalse(KeyboardFocus.shouldScroll(keyboardVisible = true, oldHeight = 320, newHeight = 0))
    }

    @Test
    fun theScriptCentresOnlyAHiddenTextFieldWithoutItsScrollMargin() {
        val script = KeyboardFocus.SCROLL_FOCUSED_FIELD_INTO_VIEW
        assertTrue(script.contains("INPUT|TEXTAREA|SELECT"))
        // A field already fully visible stays where it is
        assertTrue(script.contains("if(r.top>=0&&r.bottom<=h)return"))
        // The auth pages' 6rem scroll-margin-top would push the field half under the keyboard in landscape: set aside
        // while scrolling, then put back
        assertTrue(script.contains("e.style.scrollMarginTop='0px'"))
        assertTrue(script.contains("e.style.scrollMarginTop=m"))
        // Never window.scrollBy: a field in a web modal (fixed, own scrolling box) would move the page behind it
        assertFalse(script.contains("scrollBy"))
        // A field taller than the room left counts as in view while any part shows (no jump on every resize)
        assertTrue(script.contains("if(tall&&r.top<h&&r.bottom>0)return"))
        // Called many times, it keeps one resize listener and one timer per page
        assertTrue(script.contains("if(s.r)w.removeEventListener('resize',s.r);clearTimeout(s.t)"))
    }

    @Test
    fun theKeyboardAnimationAsksForTheFieldOnceAfterTheLastFrame() {
        val pending = mutableListOf<Pair<Runnable, Long>>()
        var runs = 0
        val settled = KeyboardFocus.Settled(
            delayMs = KeyboardFocus.SETTLE_DELAY_MS,
            post = { runnable, delay -> pending += runnable to delay },
            cancel = { runnable -> pending.removeAll { it.first === runnable } }
        ) { runs++ }

        // Every frame of the keyboard animation changes the WebView's height
        repeat(20) { settled.changed() }
        assertEquals(1, pending.size)
        assertEquals(KeyboardFocus.SETTLE_DELAY_MS, pending.single().second)

        pending.removeAt(0).first.run()
        assertEquals(1, runs)
        assertTrue(pending.isEmpty())
    }
}
