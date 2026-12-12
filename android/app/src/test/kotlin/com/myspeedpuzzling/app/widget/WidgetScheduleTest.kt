package com.myspeedpuzzling.app.widget

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class WidgetScheduleTest {
    private val minute = 60_000L

    @Test
    fun neverFetchedIsDue() {
        assertTrue(WidgetSchedule.personalDue(0L, null, 1_000_000L))
    }

    @Test
    fun followsTheServersPaceWithinBounds() {
        val fetched = 10_000_000L
        assertFalse(WidgetSchedule.personalDue(fetched, 1800, fetched + 20 * minute))
        assertTrue(WidgetSchedule.personalDue(fetched, 1800, fetched + 29 * minute))
        // Faster than 30 minutes is never honoured, slower than 6 hours neither
        assertFalse(WidgetSchedule.personalDue(fetched, 60, fetched + 10 * minute))
        assertTrue(WidgetSchedule.personalDue(fetched, 86_400, fetched + 360 * minute))
    }
}
