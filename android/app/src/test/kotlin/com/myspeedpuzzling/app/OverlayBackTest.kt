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
