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

    /** A web view as webkit treats it: start scripts run in the order they were added, a destroyed one throws */
    private class Page(val activity: String) {
        var destroyed = false
        var refuses = false
        val scripts = mutableListOf<Pair<Int, Boolean>>()
        val heard = mutableListOf<Boolean>()
        private var made = 0

        fun add(on: Boolean): () -> Unit {
            if (destroyed || refuses) throw NullPointerException()
            val script = made++ to on
            scripts += script
            return {
                if (destroyed) throw NullPointerException()
                scripts.remove(script)
            }
        }

        /** What the next page finds: the last script wins */
        val next: Boolean? get() = scripts.lastOrNull()?.second
    }

    private var failures = 0
    private val pages = ToldPages<Page>({ page, on -> page.add(on) }, { page, on -> page.heard += on }, { failures++ })

    private fun page(activity: String, on: Boolean) = Page(activity).also { pages.made(it, on) }

    @Test
    fun aSwitchReachesThePageOpenAndTheNextOnes() {
        val tab = page("first", on = false)
        assertEquals(false, tab.next)
        assertTrue("a new page finds it, nobody is told", tab.heard.isEmpty())
        pages.changed(true)
        pages.changed(true)
        assertEquals(true, tab.next)
        pages.changed(false)
        assertEquals(false, tab.next)
        assertEquals(listOf(true, false), tab.heard)
    }

    /** The crash of 2027-01-02: the activity gone while the app was away, the screen reader switched, the app back */
    @Test
    fun switchedWhileTheActivityWasGone() {
        val old = page("first", on = false)
        old.destroyed = true
        pages.gone { it === old }
        val restored = page("second", on = true)
        pages.changed(true)
        assertEquals(0, failures)
        assertTrue(old.heard.isEmpty())
        assertEquals(true, restored.next)
        assertTrue(restored.heard.isEmpty())
    }

    /** The old activity may end after the new one has begun: the new web views stay */
    @Test
    fun anActivityTakesOnlyItsOwnPagesAlong() {
        val old = page("first", on = false)
        val restored = page("second", on = false)
        pages.gone { it.activity == "first" }
        pages.changed(true)
        assertTrue(old.heard.isEmpty())
        assertEquals(listOf(true), restored.heard)
    }

    @Test
    fun switchedAfterATabWasBuiltAgain() {
        val other = page("first", on = false)
        val dead = page("first", on = false)
        dead.destroyed = true
        pages.gone { it === dead }
        val rebuilt = page("first", on = false)
        pages.changed(true)
        assertEquals(0, failures)
        assertTrue(dead.heard.isEmpty())
        assertEquals(listOf(listOf(true), listOf(true)), listOf(other.heard, rebuilt.heard))
        assertEquals(listOf(true, true), listOf(other.next, rebuilt.next))
    }

    /** Never an old 'off': the next page knows nothing then, the open one is told, the others are not held up */
    @Test
    fun aWebViewThatRefusesSaysNothingRatherThanTheOldValue() {
        val refusing = page("first", on = false)
        val other = page("first", on = false)
        refusing.refuses = true
        pages.changed(true)
        assertEquals(null, refusing.next)
        assertEquals(listOf(true), refusing.heard)
        assertEquals(true, other.next)
        assertEquals(1, failures)
        // Tried again at the next occasion
        refusing.refuses = false
        pages.changed(true)
        assertEquals(true, refusing.next)
    }

    /** Destroyed without a word to us: still no crash */
    @Test
    fun aDestroyedWebViewNobodyToldUsOfDoesNotThrow() {
        page("first", on = false).destroyed = true
        pages.changed(true)
        assertEquals("the new script, and the old one taken back", 2, failures)
    }

    /** What WebViewCompat takes as an origin, and what `location.origin` says: no path, no slash at the end */
    @Test
    fun ourAddressIsAnOrigin() {
        assertTrue(BuildConfig.BASE_URL, Regex("https?://[a-z0-9.-]+(:[0-9]+)?").matches(BuildConfig.BASE_URL))
    }
}
