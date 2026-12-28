package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class OverlayBackTest {
    @Test
    fun thePageSaysWhetherSomethingIsOpen() {
        assertTrue(OverlayBack.isOpen("""{"open":true,"metadata":{"url":"https://myspeedpuzzling.com/en/puzzles"}}"""))
        assertFalse(OverlayBack.isOpen("""{"open":false}"""))
        assertFalse(OverlayBack.isOpen("{}"))
        assertFalse(OverlayBack.isOpen("not json"))
    }

    @Test
    fun aWindowIsNotASmallList() {
        assertTrue(OverlayBack.isWindow("""{"open":true,"window":true}"""))
        // Fading in: nothing for Back to close yet, but the sheet makes room for it
        assertTrue(OverlayBack.isWindow("""{"open":false,"window":true}"""))
        assertFalse(OverlayBack.isWindow("""{"open":true,"window":false}"""))
        // A site from before
        assertFalse(OverlayBack.isWindow("""{"open":true}"""))
    }

    @Test
    fun backThePageDoesNotAnswerIsPassedOn() {
        // A replaced or never loaded page: no `change` came back while Back is still held
        assertTrue(OverlayBack.unanswered(answersBefore = 3, answersNow = 3, stillHeld = true))
        // The page answered (closed something, or said nothing is open)
        assertFalse(OverlayBack.unanswered(answersBefore = 3, answersNow = 4, stillHeld = true))
        // Released meanwhile (a new visit, an error screen): the next Back is not ours anyway
        assertFalse(OverlayBack.unanswered(answersBefore = 3, answersNow = 3, stillHeld = false))
    }
}
