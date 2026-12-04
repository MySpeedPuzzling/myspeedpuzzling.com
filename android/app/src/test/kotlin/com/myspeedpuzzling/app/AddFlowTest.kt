package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class AddFlowTest {
    @Test
    fun theAddTabKeepsAFormAsItsRoot() {
        // Saving from the Add tab's root form: the result is pushed, never the root
        assertEquals(AddFlow.Move.PUSH, AddFlow.decide(isAddForm = false, isAddTab = true, atRoot = true, topIsResult = false))
        // "Add new time" on that result: the tab starts over with the form as root - no form/result stack
        assertEquals(AddFlow.Move.NEW_ROOT, AddFlow.decide(isAddForm = true, isAddTab = true, atRoot = false, topIsResult = true))
    }

    @Test
    fun aFormPushedFromAPuzzleIsReplacedByItsResult() {
        assertEquals(AddFlow.Move.REPLACE, AddFlow.decide(isAddForm = false, isAddTab = false, atRoot = false, topIsResult = false))
        assertEquals(AddFlow.Move.REPLACE, AddFlow.decide(isAddForm = true, isAddTab = false, atRoot = false, topIsResult = true))
        assertEquals(AddFlow.Move.PUSH, AddFlow.decide(isAddForm = true, isAddTab = false, atRoot = false, topIsResult = false))
    }

    @Test
    fun theHandlersOwnProposalPassesOnce() {
        AddFlow.bypass("http://x/en/time-added/1")
        assertTrue(AddFlow.consumeBypass("http://x/en/time-added/1"))
        assertFalse(AddFlow.consumeBypass("http://x/en/time-added/1"))
        assertTrue(AddFlow.isAddTab("https://myspeedpuzzling.com/native/tab/add"))
        assertFalse(AddFlow.isAddTab("https://myspeedpuzzling.com/native/tab/puzzles"))
        assertTrue(AddFlow.isForOnePuzzle("https://x/en/puzzle-add/018d0002-0000-0000-0000-000000000001"))
        assertFalse(AddFlow.isForOnePuzzle("https://x/en/puzzle-add"))
    }

    @Test
    fun reTappingATabAtItsRootScrollsToTheTopExceptTheAddTab() {
        assertEquals(AddFlow.Reselect.SCROLL_TO_TOP, AddFlow.reselect(isAddTab = false, atRoot = true))
        // The Add tab's rule is Jan's (WP13): its root form starts over
        assertEquals(AddFlow.Reselect.RELOAD, AddFlow.reselect(isAddTab = true, atRoot = true))
        assertEquals(AddFlow.Reselect.POP_TO_ROOT, AddFlow.reselect(isAddTab = false, atRoot = false))
        assertEquals(AddFlow.Reselect.POP_TO_ROOT, AddFlow.reselect(isAddTab = true, atRoot = false))
    }
}
