package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Back over text that is not saved: the same table as iOS's LeaveGuardTests */
class LeaveGuardTest {
    @Test
    fun thePageSaysWhetherItIsHeld() {
        assertTrue(LeaveGuard.isHeld("""{"held":true,"metadata":{"url":"https://myspeedpuzzling.com/en/edit-profile"}}"""))
        assertFalse(LeaveGuard.isHeld("""{"held":false}"""))
        assertFalse(LeaveGuard.isHeld("{}"))
        assertFalse(LeaveGuard.isHeld("not json"))
    }

    @Test
    fun aPageThatDoesNotAnswerIsLeft() {
        val guard = LeaveGuard()
        val question = guard.ask()
        assertNotNull(question)
        assertNull("a second Back waits with the first", guard.ask())
        assertTrue(guard.isUnanswered(question!!))
    }

    @Test
    fun anAnsweredQuestionStaysWithThePage() {
        val guard = LeaveGuard()
        val first = guard.ask()!!
        guard.answered()
        assertFalse(guard.isUnanswered(first))
        // "Keep editing", Back again: a question of its own, the first one's time means nothing to it
        val second = guard.ask()!!
        assertEquals(first + 1, second)
        assertFalse(guard.isUnanswered(first))
        assertTrue(guard.isUnanswered(second))
    }

    @Test
    fun aQuestionNobodyAnsweredIsGivenUpOnce() {
        // A reload or error screen meanwhile: the page never says `asked`, the next Back must still ask
        val guard = LeaveGuard()
        val question = guard.ask()!!
        assertTrue(guard.giveUp(question))
        assertFalse(guard.giveUp(question))
        assertNotNull(guard.ask())
    }
}
