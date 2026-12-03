package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class OverlayBackTest {
    @Test
    fun backIsOursOnlyForAnOpenOverlayOnThePageInFront() {
        assertTrue(OverlayBack.handlesBack(open = true, started = true, shown = true))
        // Nothing open: Hotwire pops the page, or the system leaves the app (predictive back-to-home)
        assertFalse(OverlayBack.handlesBack(open = false, started = true, shown = true))
        // Another tab in front (its view is hidden, the fragment still started)
        assertFalse(OverlayBack.handlesBack(open = true, started = true, shown = false))
        // A page pushed over it
        assertFalse(OverlayBack.handlesBack(open = true, started = false, shown = true))
    }

    @Test
    fun thePageSaysWhetherSomethingIsOpen() {
        assertTrue(OverlayBack.isOpen("""{"open":true,"metadata":{"url":"https://myspeedpuzzling.com/en/puzzles"}}"""))
        assertFalse(OverlayBack.isOpen("""{"open":false}"""))
        assertFalse(OverlayBack.isOpen("{}"))
        assertFalse(OverlayBack.isOpen("not json"))
    }
}
