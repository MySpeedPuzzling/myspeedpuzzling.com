package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class QuestionButtonTest {
    private val hint = QuestionButton.parse("""{"question":"Remove it?","button":" Remove "}""", now = 1000)

    @Test
    fun theVerbStandsOnTheButtonOfItsQuestion() {
        assertEquals("Remove", QuestionButton.of("Remove it?", hint, now = 1050))
        // Another question, or one asked much later by something else
        assertNull(QuestionButton.of("Leave?", hint, now = 1050))
        assertNull(QuestionButton.of("Remove it?", hint, now = 4001))
        assertNull(QuestionButton.of("Remove it?", null, now = 1050))
    }

    @Test
    fun nothingToSayIsNoHint() {
        assertNull(QuestionButton.parse("""{"question":"Remove it?","button":" "}""", now = 0))
        assertNull(QuestionButton.parse("""{"button":"Remove"}""", now = 0))
        assertNull(QuestionButton.parse("not json", now = 0))
        assertEquals(40, QuestionButton.parse("""{"question":"?","button":"${"x".repeat(80)}"}""", now = 0)?.button?.length)
    }
}
