package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.TabStartOver.Poll
import com.myspeedpuzzling.app.TabStartOver.Step
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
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
        assertEquals(Step.IN_FRONT, TabStartOver.step(navigatorReady = false, hasPages = false, inFront = true, preloading = true))
    }

    @Test
    fun theTabInFrontIsNeverResetButStartsOverWhereItIs() {
        // A reset there stays blank in Hotwire Android 1.4.1; not ready yet (its first load): it waits in front
        assertEquals(Step.IN_FRONT, TabStartOver.step(navigatorReady = true, hasPages = true, inFront = true))
        assertEquals(Step.IN_FRONT, TabStartOver.step(navigatorReady = false, hasPages = true, inFront = true))
    }

    @Test
    fun theTabInFrontTakesItsStartUrlOnlyOnceSettled() {
        fun poll(
            ready: Boolean = true, first: Boolean = true, running: Boolean = false, session: Boolean = true,
            progress: Int = 100, location: String? = "http://localhost/en/puzzle", attempt: Int = 0
        ) = TabStartOver.frontPoll(ready, first, running, session, progress, location, attempt)

        assertEquals(TabStartOver.FrontPoll.ROUTE, poll())
        // A pushed page popped by clearAll: its first screen's restore visit still runs - a replace now went blank
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(running = true))
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(first = false))
        // The tab's first load: still the start URL before its redirect
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(location = "http://localhost/native/tab/add"))
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(location = null))
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(ready = false))
        // Soft: the session or the WebView's progress - waited for 2 s only
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(progress = 60))
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(session = false, attempt = TabStartOver.FRONT_SOFT_ATTEMPTS - 1))
        assertEquals(TabStartOver.FrontPoll.ROUTE, poll(progress = 60, attempt = TabStartOver.FRONT_SOFT_ATTEMPTS))
        assertEquals(TabStartOver.FrontPoll.ROUTE, poll(session = false, attempt = TabStartOver.FRONT_SOFT_ATTEMPTS))
        assertEquals(2_000L, TabStartOver.POLL_MS * TabStartOver.FRONT_SOFT_ATTEMPTS)
    }

    @Test
    fun aRunningVisitIsWaitedForUpToTwentySeconds() {
        // Review of #595: a restore visit longer than 2 s on a slow network was replaced mid-load - the tab went blank
        fun poll(running: Boolean = true, first: Boolean = true, location: String? = "http://localhost/en/hub", attempt: Int) =
            TabStartOver.frontPoll(true, first, running, true, 100, location, attempt)

        assertEquals(TabStartOver.FrontPoll.WAIT, poll(attempt = TabStartOver.FRONT_SOFT_ATTEMPTS))
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(attempt = TabStartOver.FRONT_HARD_ATTEMPTS - 1))
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(running = false, first = false, attempt = 100))
        assertEquals(TabStartOver.FrontPoll.WAIT, poll(running = false, location = "http://localhost/native/tab/home", attempt = 100))
        // Then it goes anyway - also the way out of a visit whose end was never reported
        assertEquals(TabStartOver.FrontPoll.ROUTE, poll(attempt = TabStartOver.FRONT_HARD_ATTEMPTS))
        assertEquals(20_000L, TabStartOver.POLL_MS * TabStartOver.FRONT_HARD_ATTEMPTS)
        // Never before the tab's navigator is ready
        assertEquals(TabStartOver.FrontPoll.WAIT, TabStartOver.frontPoll(false, false, false, true, 100, null, 500))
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
    fun aTabThatCameToTheFrontMeanwhileStartsOverWhereItIs() {
        // The player tapped it while it waited: a reset now would leave it blank, dropping it left the old account's page
        assertEquals(Poll.IN_FRONT, TabStartOver.poll(inFront = true, canNavigate = true, navigatorReady = true, attempt = 3))
        assertEquals(Poll.WAIT, TabStartOver.poll(inFront = true, canNavigate = true, navigatorReady = false, attempt = 3))
    }

    private val tabs = listOf("home", "puzzles", "add", "community", "profile")

    @Test
    fun aChangeReportedInFrontStartsEveryOtherTabOver() {
        // Signed in on the Profile tab and stayed there: as before
        assertEquals(
            TabStartOver.Plan(hidden = listOf("home", "puzzles", "add", "community")),
            TabStartOver.plan(tabs, reporter = "profile", front = "profile", signedOut = false)
        )
        // Signed out on Home: Home shows the welcome page already
        assertEquals(
            TabStartOver.Plan(hidden = listOf("puzzles", "add", "community", "profile")),
            TabStartOver.plan(tabs, reporter = "home", front = "home", signedOut = true)
        )
    }

    @Test
    fun theTabInFrontStartsOverWhenAnotherTabReported() {
        // #594 review: signed in (or as someone else) on Profile, Puzzles tapped before Profile's page reported - Puzzles
        // was excluded as "the tab in front" and kept the old account's page, Profile (already right) was reset
        assertEquals(
            TabStartOver.Plan(hidden = listOf("home", "add", "community"), front = "puzzles"),
            TabStartOver.plan(tabs, reporter = "profile", front = "puzzles", signedOut = false)
        )
        // The same with Home tapped: no landing anywhere on a sign-in
        assertEquals(
            TabStartOver.Plan(hidden = listOf("puzzles", "add", "community"), front = "home"),
            TabStartOver.plan(tabs, reporter = "profile", front = "home", signedOut = false)
        )
    }

    @Test
    fun aSignOutOnAnotherTabLandsAtHome() {
        // In the ☰ sheet of Puzzles, still there: Home starts over and is selected, then Puzzles (its welcome page is
        // Home's) - as before
        assertEquals(
            TabStartOver.Plan(hidden = listOf("add", "community", "profile"), landAtHome = true, afterHome = listOf("puzzles")),
            TabStartOver.plan(tabs, reporter = "puzzles", front = "puzzles", signedOut = true)
        )
        // Community tapped before Puzzles' page reported: still lands at Home, Puzzles and Community both start over
        assertEquals(
            TabStartOver.Plan(hidden = listOf("puzzles", "add", "profile"), landAtHome = true, afterHome = listOf("community")),
            TabStartOver.plan(tabs, reporter = "puzzles", front = "community", signedOut = true)
        )
    }

    @Test
    fun aSignOutWithHomeTappedMeanwhileStartsHomeOverWhereItIs() {
        assertEquals(
            TabStartOver.Plan(hidden = listOf("puzzles", "add", "community", "profile"), front = "home"),
            TabStartOver.plan(tabs, reporter = "puzzles", front = "home", signedOut = true)
        )
    }

    @Test
    fun aSignOutReportedByHomeLeavesThePlayerWhereTheyAre() {
        // Signed out from Home's sheet, then Community tapped: Home has the welcome page, Community starts over there
        assertEquals(
            TabStartOver.Plan(hidden = listOf("puzzles", "add", "profile"), front = "community"),
            TabStartOver.plan(tabs, reporter = "home", front = "community", signedOut = true)
        )
    }

    @Test
    fun theTabThatReportedNeverStartsOverExceptForTheWelcomePage() {
        for (reporter in tabs) for (front in tabs) {
            val signedIn = TabStartOver.plan(tabs, reporter, front, signedOut = false)
            val all = signedIn.hidden + listOfNotNull(signedIn.front) + signedIn.afterHome
            assertEquals(tabs - reporter, tabs.filter { it in all })
        }
    }

    @Test
    fun noResetAfterTheActivitySavedItsState() {
        // The player pressed Home while it waited: put off until the activity is started again
        assertEquals(Poll.DEFER, TabStartOver.poll(inFront = false, canNavigate = false, navigatorReady = true, attempt = 0))
        assertEquals(Poll.DEFER, TabStartOver.poll(inFront = false, canNavigate = false, navigatorReady = false, attempt = 5))
    }

    @Test
    fun anAccountSwitchDropsThePreviousAccountsPagesUnderTheReporter() {
        val profile = "http://localhost/en/player-profile/018d0002-0000-0000-0000-000000000003"
        // In front, pages under it: back to the first screen (fresh), this page pushed again
        assertEquals(TabStartOver.PreviousAccount.CLEAR_THEN_PUSH, TabStartOver.previousAccount(atFirstScreen = false, inFront = true, location = profile))
        // Nothing under it
        assertEquals(TabStartOver.PreviousAccount.NOTHING, TabStartOver.previousAccount(atFirstScreen = true, inFront = true, location = profile))
        // The player switched tabs before the report: it starts over like the others
        assertEquals(TabStartOver.PreviousAccount.START_OVER_HIDDEN, TabStartOver.previousAccount(atFirstScreen = false, inFront = false, location = profile))
    }

    @Test
    fun anAccountDropIsNeverLostWhenThePlayerLeavesTheTab() {
        // Another tab tapped, or the app put away, before the reporting page settled: kept for later
        assertEquals(TabStartOver.AccountDropWait.LATER, TabStartOver.accountDropWait(inFront = false, canNavigate = true, sheetUp = false))
        assertEquals(TabStartOver.AccountDropWait.LATER, TabStartOver.accountDropWait(inFront = true, canNavigate = false, sheetUp = false))
        assertEquals(TabStartOver.AccountDropWait.LATER, TabStartOver.accountDropWait(inFront = false, canNavigate = true, sheetUp = true))
        // Back in front: it goes on
        assertEquals(TabStartOver.AccountDropWait.GO, TabStartOver.accountDropWait(inFront = true, canNavigate = true, sheetUp = false))
    }

    @Test
    fun anAccountDropNeverClosesASheet() {
        // "Set a fresh password?" (an Auth0-legacy account) reports the switch from its sheet: waited out
        assertEquals(TabStartOver.AccountDropWait.SHEET, TabStartOver.accountDropWait(inFront = true, canNavigate = true, sheetUp = true))
    }

    @Test
    fun theSignInLinksCheckPageIsNeverAskedAgain() {
        val check = "http://localhost/login-link/check?user=a&expires=1&hash=x"
        assertTrue(TabStartOver.isSingleUse(check))
        assertEquals(TabStartOver.PreviousAccount.CLEAR, TabStartOver.previousAccount(atFirstScreen = false, inFront = true, location = check))
        assertFalse(TabStartOver.isSingleUse("http://localhost/en/player-profile/x?from=/login-link/check"))
    }

    @Test
    fun aSecondFrontStartOverWhileOneWaitsJoinsIt() {
        // A state change, then an account change, while the tab in front still waits for its visit to end: one REPLACE
        val chains = TabStartOver.FrontChains()
        assertEquals(true, chains.begin("puzzles"))
        assertEquals(false, chains.begin("puzzles"))
        // Another tab has its own chain
        assertEquals(true, chains.begin("home"))
    }

    @Test
    fun aReportAfterTheReplaceStartsANewChain() {
        // The REPLACE was routed (or the chain went hidden / was put off): the next report may name the next account
        val chains = TabStartOver.FrontChains()
        chains.begin("puzzles")
        chains.end("puzzles")
        assertEquals(true, chains.begin("puzzles"))
    }
}
