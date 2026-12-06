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
    fun reTappingATabAtItsRootTapsThePagesRetapLinkOrScrollsToTheTop() {
        // Every tab on its root, Add's form too (F11): the You page's link to the own profile (F9), else the top
        for (rootIsAddForm in listOf(true, false)) {
            assertEquals(AddFlow.Reselect.ROOT_TAP, AddFlow.reselect(isAddTab = false, atRoot = true, rootIsAddForm = rootIsAddForm))
        }
        assertEquals(AddFlow.Reselect.ROOT_TAP, AddFlow.reselect(isAddTab = true, atRoot = true, rootIsAddForm = true))
        // Add's root that is not the form (a guest's gate) loads again
        assertEquals(AddFlow.Reselect.RELOAD, AddFlow.reselect(isAddTab = true, atRoot = true, rootIsAddForm = false))
    }

    @Test
    fun reTappingATabDeeperInGoesBackToItsRoot() {
        // Add after a save (the recap pushed over the root form): the root form, loaded fresh by its restore visit
        for (isAddTab in listOf(true, false)) {
            for (rootIsAddForm in listOf(true, false)) {
                assertEquals(AddFlow.Reselect.POP_TO_ROOT, AddFlow.reselect(isAddTab = isAddTab, atRoot = false, rootIsAddForm = rootIsAddForm))
            }
        }
    }

    @Test
    fun theRootTapFollowsTheMarkedLinkElseScrollsToTheTop() {
        assertTrue(AddFlow.ROOT_TAP.contains("a[data-native-tab-retap][href]"))
        assertTrue(AddFlow.ROOT_TAP.contains("a.origin===location.origin"))
        assertTrue(AddFlow.ROOT_TAP.contains(".click()"))
        assertTrue(AddFlow.ROOT_TAP.contains("window.scrollTo({top:0,behavior:'smooth'})"))
    }

    @Test
    fun aGuestsQuickActionReplacesTheAddTabsGate() {
        // One gate (with the quick action's words), not a second one over the tab's own
        assertEquals(
            AddFlow.Move.REPLACE,
            AddFlow.incomingMove("http://localhost/native/shortcut/stopwatch", isAddTab = true, atRoot = true, rootIsAddForm = false)
        )
        assertEquals(
            AddFlow.Move.REPLACE,
            AddFlow.incomingMove("http://localhost/native/shortcut/add", isAddTab = true, atRoot = true, rootIsAddForm = false)
        )
    }

    @Test
    fun everythingElseFromOutsideIsPushed() {
        // Signed in: the stopwatch over the add form
        assertEquals(AddFlow.Move.PUSH, AddFlow.incomingMove("http://localhost/native/shortcut/stopwatch", true, atRoot = true, rootIsAddForm = true))
        // A page pushed on the tab already: on top of it
        assertEquals(AddFlow.Move.PUSH, AddFlow.incomingMove("http://localhost/native/shortcut/stopwatch", true, atRoot = false, rootIsAddForm = false))
        // Another tab (Scan opens in Puzzles), a link, a push
        assertEquals(AddFlow.Move.PUSH, AddFlow.incomingMove("http://localhost/native/shortcut/scan", isAddTab = false, atRoot = true, rootIsAddForm = false))
        assertEquals(AddFlow.Move.PUSH, AddFlow.incomingMove("http://localhost/en/puzzle/123", isAddTab = true, atRoot = true, rootIsAddForm = false))
    }

    @Test
    fun anAddRootThatIsNotTheFormStartsOverOnReTap() {
        // A guest's gate, or the stopwatch a quick action's gate went on to after signing in
        assertEquals(AddFlow.Reselect.RELOAD, AddFlow.reselect(isAddTab = true, atRoot = true, rootIsAddForm = false))
    }
}
