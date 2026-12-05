package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.TabStartOver.Poll
import com.myspeedpuzzling.app.TabStartOver.Step
import org.junit.Assert.assertEquals
import org.junit.Test

class TabStartOverTest {
    @Test
    fun aReadyHiddenTabIsReset() {
        assertEquals(Step.RESET, TabStartOver.step(navigatorReady = true, hasPages = true, inFront = false))
    }

    @Test
    fun aTabNeverOpenedHasNothingToReset() {
        assertEquals(Step.NOTHING, TabStartOver.step(navigatorReady = false, hasPages = false, inFront = false))
    }

    @Test
    fun aTabRestoredAfterARecreationIsResetToo() {
        // Jan's phone 2026-12-03: the Profile tab came back with the old account's profile, not ready until selected -
        // skipped before, so it kept that page after signing out
        assertEquals(Step.BUILD_THEN_RESET, TabStartOver.step(navigatorReady = false, hasPages = true, inFront = false))
    }

    @Test
    fun aTabThePreloadStartedIsResetOnceReady() {
        // A sign-in link opened at launch signs in while the hidden tabs still load as a guest (TabPreload): before
        // its first page is attached the tab has no pages yet, and was skipped - it kept the guest page
        assertEquals(Step.BUILD_THEN_RESET, TabStartOver.step(navigatorReady = false, hasPages = false, inFront = false, preloading = true))
        assertEquals(Step.RESET, TabStartOver.step(navigatorReady = true, hasPages = true, inFront = false, preloading = true))
        assertEquals(Step.NOTHING, TabStartOver.step(navigatorReady = false, hasPages = false, inFront = true, preloading = true))
    }

    @Test
    fun theTabInFrontIsNeverReset() {
        // Hotwire Android 1.4.1 leaves it blank
        assertEquals(Step.NOTHING, TabStartOver.step(navigatorReady = true, hasPages = true, inFront = true))
        assertEquals(Step.NOTHING, TabStartOver.step(navigatorReady = false, hasPages = true, inFront = true))
    }

    @Test
    fun aReadyHiddenTabIsResetAtOnce() {
        assertEquals(Poll.RESET, TabStartOver.poll(inFront = false, canNavigate = true, navigatorReady = true, attempt = 0))
    }

    @Test
    fun readinessIsCheckedAgainForTwoSecondsAtMost() {
        assertEquals(Poll.WAIT, TabStartOver.poll(inFront = false, canNavigate = true, navigatorReady = false, attempt = 0))
        assertEquals(Poll.WAIT, TabStartOver.poll(inFront = false, canNavigate = true, navigatorReady = false, attempt = TabStartOver.MAX_ATTEMPTS - 1))
        assertEquals(Poll.DROP, TabStartOver.poll(inFront = false, canNavigate = true, navigatorReady = false, attempt = TabStartOver.MAX_ATTEMPTS))
        assertEquals(2_000L, TabStartOver.POLL_MS * TabStartOver.MAX_ATTEMPTS)
    }

    @Test
    fun aTabThatCameToTheFrontMeanwhileIsLeftAlone() {
        // The player tapped it while it waited, or Home was selected: a reset now would leave it blank
        assertEquals(Poll.DROP, TabStartOver.poll(inFront = true, canNavigate = true, navigatorReady = true, attempt = 3))
    }

    @Test
    fun noResetAfterTheActivitySavedItsState() {
        // The player pressed Home while it waited: put off until the activity is started again
        assertEquals(Poll.DEFER, TabStartOver.poll(inFront = false, canNavigate = false, navigatorReady = true, attempt = 0))
        assertEquals(Poll.DEFER, TabStartOver.poll(inFront = false, canNavigate = false, navigatorReady = false, attempt = 5))
    }
}
