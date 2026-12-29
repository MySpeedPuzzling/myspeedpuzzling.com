package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class EmptyPageTest {
    private val white = 0xFFFFFFFF.toInt()

    private fun screen(vararg other: Int) = IntArray(EmptyPage.WIDTH * EmptyPage.HEIGHT) { other.getOrElse(it) { white } }

    @Test
    fun onlyOneLightColourEverywhereIsEmpty() {
        assertTrue(EmptyPage.isEmpty(screen()))
        assertTrue("the copy rounds", EmptyPage.isEmpty(screen(0xFFFEFEFE.toInt())))
        assertFalse("a line of grey text", EmptyPage.isEmpty(screen(white, 0xFFF4F4F4.toInt())))
        // A video or the scanner before its first picture
        assertFalse(EmptyPage.isEmpty(IntArray(8) { 0xFF000000.toInt() }))
        assertFalse(EmptyPage.isEmpty(IntArray(0)))
    }

    @Test
    fun theDarkLooksGroundAloneIsEmptyToo() {
        val ground = EmptyPage.DARK_GROUND
        fun dark(vararg other: Int) = IntArray(EmptyPage.WIDTH * EmptyPage.HEIGHT) { other.getOrElse(it) { ground } }
        assertTrue(EmptyPage.isEmpty(dark()))
        assertFalse("a card", EmptyPage.isEmpty(dark(ground, 0xFF1C243A.toInt())))
        assertFalse("another dark colour", EmptyPage.isEmpty(IntArray(8) { 0xFF1C243A.toInt() }))
    }

    @Test
    fun onlyAPageWithNothingInsideIsLoadedAgain() {
        assertTrue(EmptyPage.Facts(true, text = 0, elements = 0, readyState = "complete").nothingInside)
        // There but not painted: it may hold what the player typed, or a photo being sent
        assertFalse(EmptyPage.Facts(true, text = 400, elements = 0, readyState = "complete").nothingInside)
        assertFalse(EmptyPage.Facts(true, text = 0, elements = 1, readyState = "complete").nothingInside)
        assertFalse(EmptyPage.Facts(true, text = 0, elements = 0, readyState = "loading").nothingInside)
        assertFalse(EmptyPage.Facts(false).nothingInside)
    }

    @Test
    fun theReportSaysWhichKindOfEmpty() {
        val empty = EmptyPage.Facts(true, text = 0, elements = 0, readyState = "complete")
        assertEquals("nothing inside", EmptyPage.kind("self", empty))
        assertEquals("not painted", EmptyPage.kind("self", empty.copy(text = 12)))
        assertEquals("no answer", EmptyPage.kind("self", EmptyPage.Facts(false)))
        assertEquals("web view elsewhere", EmptyPage.kind("none", empty))
    }

    @Test
    fun aPageThatSaysNothingUsableDidNotAnswer() {
        assertEquals(
            EmptyPage.Facts(true, text = 3, elements = 1, height = 712, scrollY = 40, readyState = "complete", visibility = "visible"),
            EmptyPage.parse("\"{\\\"text\\\":3,\\\"elements\\\":1,\\\"height\\\":712,\\\"scroll_y\\\":40,\\\"ready\\\":\\\"complete\\\",\\\"visibility\\\":\\\"visible\\\"}\"")
        )
        assertEquals(EmptyPage.Facts(false), EmptyPage.parse("null"))
        assertEquals(EmptyPage.Facts(false), EmptyPage.parse(null))
        assertEquals(EmptyPage.Facts(false), EmptyPage.parse("\"{}\""))
    }
}
