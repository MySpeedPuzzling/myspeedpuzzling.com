package com.myspeedpuzzling.app

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** Jan's F6/F7 (2026-12-05): the loading state's numbers and the A-sweep logo files (iOS: LoadingStateTests) */
class PageLoadingTest {
    @Test
    fun theLogoWaitsAndTheFadeIsShort() {
        assertEquals(400L, PageLoading.SPINNER_DELAY_MS)
        assertEquals(150L, PageLoading.FADE_IN_MS)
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
