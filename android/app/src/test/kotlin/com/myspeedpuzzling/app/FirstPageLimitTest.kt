package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class FirstPageLimitTest {
    private var now = 0L

    /** The second in which the load runs out of time, null when it never does */
    private fun endsAt(seconds: Int, open: (Int) -> Boolean = { true }, progress: (Int) -> Int): Int? {
        val watch = FirstPageLimit.Watch()
        for (second in 1..seconds) {
            now += 1_000
            if (watch.tick(now, open(second), progress(second))) return second
        }
        return null
    }

    @Test
    fun aServerThatNeverAnswersEndsTheLoad() {
        assertEquals(17, endsAt(60) { 10 })
    }

    @Test
    fun aSlowPageThatStillComesInIsNotCutOff() {
        assertNull(endsAt(300) { second -> if (second < 14) 10 else 10 + second / 30 * 5 + 5 })
    }

    @Test
    fun aPageThatStopsHalfWayEndsLater() {
        assertEquals(45, endsAt(120) { second -> if (second < 5) 10 else 60 })
    }

    @Test
    fun timeAwayFromTheAppDoesNotCount() {
        // Away from the 6th to the 25th second
        assertEquals(38, endsAt(60, open = { it !in 6..25 }) { 10 })
    }
}
