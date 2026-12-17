package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class HeldBackTest {
    @Test
    fun backIsOursOnlyForThePageInFront() {
        assertTrue(HeldBack.handlesBack(held = true, started = true, shown = true))
        // Nothing held: Hotwire pops the page, or the system leaves the app (predictive back-to-home)
        assertFalse(HeldBack.handlesBack(held = false, started = true, shown = true))
        // Another tab in front (its view is hidden, the fragment still started)
        assertFalse(HeldBack.handlesBack(held = true, started = true, shown = false))
        // A page pushed over it
        assertFalse(HeldBack.handlesBack(held = true, started = false, shown = true))
    }
}
