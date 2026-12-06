package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.TabVisibility.Step
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class TabVisibilityTest {
    @Test
    fun aHiddenTabIsPausedOnce() {
        assertEquals(Step.PAUSE, TabVisibility.step(isPaused = false, shown = false))
        assertNull(TabVisibility.step(isPaused = true, shown = false))
    }

    @Test
    fun theTabInFrontIsResumedOnce() {
        assertEquals(Step.RESUME, TabVisibility.step(isPaused = true, shown = true))
        assertNull(TabVisibility.step(isPaused = false, shown = true))
    }
}
