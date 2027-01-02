package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class ScreenReaderTest {
    @Test
    fun exploringByTouchCountsOnlyWithAccessibilityOn() {
        assertTrue(ScreenReader.isOn(enabled = true, touchExploration = true))
        assertFalse(ScreenReader.isOn(enabled = false, touchExploration = true))
        assertFalse(ScreenReader.isOn(enabled = true, touchExploration = false))
        assertFalse(ScreenReader.isOn(enabled = false, touchExploration = false))
    }

    /** Only the page itself and only ours; the value is there, nobody is told */
    @Test
    fun aNewPageFindsTheValue() {
        assertEquals(
            "if (window === window.top && location.origin === 'https://msp.test') { window.mspScreenReader = 'on'; }",
            ScreenReader.startScript(on = true, origin = "https://msp.test")
        )
        assertTrue(ScreenReader.startScript(on = false, origin = "https://msp.test").contains("window.mspScreenReader = 'off';"))
    }

    /** The value first, then the event without any detail */
    @Test
    fun anOpenPageHearsOfAChange() {
        assertEquals(
            "if (window === window.top && location.origin === 'https://msp.test') { window.mspScreenReader = 'off';" +
                " document.dispatchEvent(new Event('msp:screen-reader')); }",
            ScreenReader.changeScript(on = false, origin = "https://msp.test")
        )
    }

    /** What WebViewCompat takes as an origin, and what `location.origin` says: no path, no slash at the end */
    @Test
    fun ourAddressIsAnOrigin() {
        assertTrue(BuildConfig.BASE_URL, Regex("https?://[a-z0-9.-]+(:[0-9]+)?").matches(BuildConfig.BASE_URL))
    }
}
