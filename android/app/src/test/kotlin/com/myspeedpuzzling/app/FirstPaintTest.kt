package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class FirstPaintTest {
    @Test
    fun theSplashStaysUntilAPageIsShown() {
        assertTrue(FirstPaint.keep(ready = false, now = 1_000, deadline = 3_500))
        assertFalse(FirstPaint.keep(ready = true, now = 1_000, deadline = 3_500))
    }

    @Test
    fun neverLongerThanTheCap() {
        // A slow network or a page that never reports: the app shows itself after 2.5 s anyway
        assertFalse(FirstPaint.keep(ready = false, now = 3_500, deadline = 3_500))
        assertFalse(FirstPaint.keep(ready = false, now = 9_000, deadline = 3_500))
    }

    @Test
    fun aNewActivityHoldsItsSplashAgain() {
        FirstPaint.start(now = 0)
        FirstPaint.pageShown()
        assertFalse(FirstPaint.keepSplash(now = 100))
        FirstPaint.start(now = 10_000)
        assertTrue(FirstPaint.keepSplash(now = 10_100))
        assertFalse(FirstPaint.keepSplash(now = 10_000 + FirstPaint.MAX_HOLD_MS))
    }
}
