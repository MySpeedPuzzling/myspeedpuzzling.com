package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class TabStartOverTest {
    @Test
    fun aReadyTabIsReset() {
        assertEquals(TabStartOver.Step.RESET, TabStartOver.step(navigatorReady = true, hasPages = true))
    }

    @Test
    fun aTabNeverOpenedHasNothingToReset() {
        assertEquals(TabStartOver.Step.NOTHING, TabStartOver.step(navigatorReady = false, hasPages = false))
    }

    @Test
    fun aTabRestoredAfterARecreationIsResetToo() {
        // Jan's phone 2026-12-03: the Profile tab came back with the old account's profile, not ready until selected -
        // skipped before, so it kept that page after signing out
        assertEquals(TabStartOver.Step.BUILD_THEN_RESET, TabStartOver.step(navigatorReady = false, hasPages = true))
    }

    @Test
    fun readinessIsCheckedAgainForTwoSecondsAtMost() {
        assertTrue(TabStartOver.shouldRetry(navigatorReady = false, attempt = 0))
        assertTrue(TabStartOver.shouldRetry(navigatorReady = false, attempt = TabStartOver.MAX_ATTEMPTS - 1))
        assertFalse(TabStartOver.shouldRetry(navigatorReady = false, attempt = TabStartOver.MAX_ATTEMPTS))
        assertFalse(TabStartOver.shouldRetry(navigatorReady = true, attempt = 0))
        assertEquals(2_000L, TabStartOver.POLL_MS * TabStartOver.MAX_ATTEMPTS)
    }
}
