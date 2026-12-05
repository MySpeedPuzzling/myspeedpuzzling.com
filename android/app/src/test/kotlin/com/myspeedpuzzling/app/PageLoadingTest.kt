package com.myspeedpuzzling.app

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** Jan's F6/F7/F13 (2026-12-05): the loading state's numbers, its decision and the A-sweep logo files (iOS: LoadingStateTests) */
class PageLoadingTest {
    /** The same numbers as iOS (docs/features/mobile-apps/native-chrome.md "Loading state", from the measured waits) */
    @Test
    fun theNumbers() {
        assertEquals(800L, PageLoading.LOGO_DELAY_MS)
        assertEquals(250L, PageLoading.LOGO_FADE_IN_MS)
        assertEquals(60L, PageLoading.LOGO_COMMIT_MS)
        assertEquals(400L, PageLoading.LOGO_MIN_VISIBLE_MS)
        assertEquals(150L, PageLoading.FADE_MS)
    }

    /** Up to the commit point the ease-in curve cubic-bezier(0.42, 0, 1, 1) keeps the logo under 10 % opacity */
    @Test
    fun theLogoIsUnseenUntilTheCommitPoint() {
        val opacity = easeIn(PageLoading.LOGO_COMMIT_MS.toDouble() / PageLoading.LOGO_FADE_IN_MS)
        assertTrue("$opacity", opacity < 0.1)
        assertTrue("not later than needed: $opacity", opacity > 0.05)
    }

    /** F13: a page arriving while the logo is still under 10 % takes it away at once; a shown logo stays its minimum */
    @Test
    fun aPageWaitsOnlyForALogoThatIsShown() {
        assertFalse("a fast page: no logo", PageLoading.logoShown(null, animationsOn = true))
        assertFalse("still under 10 %", PageLoading.logoShown(50, animationsOn = true))
        assertTrue(PageLoading.logoShown(60, animationsOn = true))
        assertTrue("animations off: the still logo at once", PageLoading.logoShown(0, animationsOn = false))

        assertEquals("a fast page: no wait", 0L, PageLoading.revealHoldMs(null, animationsOn = true))
        assertEquals("unseen: it goes at once", 0L, PageLoading.revealHoldMs(30, animationsOn = true))
        assertEquals("just shown: the whole minimum", 400L, PageLoading.revealHoldMs(60, animationsOn = true))
        assertEquals(200L, PageLoading.revealHoldMs(260, animationsOn = true))
        assertEquals(0L, PageLoading.revealHoldMs(460, animationsOn = true))
        assertEquals("a slow page: at once", 0L, PageLoading.revealHoldMs(2000, animationsOn = true))
        assertEquals(350L, PageLoading.revealHoldMs(50, animationsOn = false))
        assertEquals(0L, PageLoading.revealHoldMs(400, animationsOn = false))
    }

    /** cubic-bezier(0.42, 0, 1, 1): the opacity at a fraction of the time (bisection on the curve's parameter) */
    private fun easeIn(time: Double): Double {
        fun x(s: Double) = 3 * (1 - s) * (1 - s) * s * 0.42 + 3 * (1 - s) * s * s + s * s * s
        var low = 0.0
        var high = 1.0
        repeat(60) {
            val mid = (low + high) / 2
            if (x(mid) < time) low = mid else high = mid
        }
        val s = (low + high) / 2
        return 3 * (1 - s) * s * s + s * s * s
    }

    /** An animated WebP (RIFF + WEBP + an ANIM chunk), not a still frame some export left behind */
    @Test
    fun theLogoIsAnAnimatedWebp() {
        val bytes = File("src/main/res/raw/loading_sweep.webp").readBytes()
        assertEquals("RIFF", String(bytes, 0, 4, Charsets.US_ASCII))
        assertEquals("WEBP", String(bytes, 8, 4, Charsets.US_ASCII))
        assertTrue("no ANIM chunk", String(bytes, Charsets.ISO_8859_1).contains("ANIM"))
        assertTrue(File("src/main/res/drawable-nodpi/loading_sweep_static.png").isFile)
    }
}
