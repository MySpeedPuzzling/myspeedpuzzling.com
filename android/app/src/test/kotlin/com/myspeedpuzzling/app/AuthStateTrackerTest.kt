package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test

class AuthStateTrackerTest {
    @Before
    fun setUp() = AuthStateTracker.forget()

    @Test
    fun theFirstReportIsOnlyTheBaseline() {
        assertFalse(AuthStateTracker.record(signedIn = true))
    }

    @Test
    fun aChangeIsReportedOnceAndTheTabsThatFollowChangeNothing() {
        AuthStateTracker.record(signedIn = true)

        assertTrue(AuthStateTracker.record(signedIn = false))
        // The reset tabs load and report the same state - no ping-pong
        assertFalse(AuthStateTracker.record(signedIn = false))
        assertFalse(AuthStateTracker.record(signedIn = false))

        assertTrue(AuthStateTracker.record(signedIn = true))
    }

    @Test
    fun anotherAccountIsAChangeToo() {
        AuthStateTracker.record(signedIn = true, account = "player-a")

        // The e-mailed sign-in link of another address: signed in before and after
        assertTrue(AuthStateTracker.record(signedIn = true, account = "player-b"))
        assertFalse(AuthStateTracker.record(signedIn = true, account = "player-b"))
        // A page that names no account (rendered before the server sent it) changes nothing
        assertFalse(AuthStateTracker.record(signedIn = true, account = null))
        assertFalse(AuthStateTracker.record(signedIn = true, account = "player-b"))
        // Out and in as someone else: one change each
        assertTrue(AuthStateTracker.record(signedIn = false, account = null))
        assertTrue(AuthStateTracker.record(signedIn = true, account = "player-a"))
    }

    @Test
    fun aPageInFrontAlwaysCounts() {
        assertTrue(AuthStateTracker.counts(inFront = true, startedInFront = true))
        // Selected while the app loaded it hidden (a preloaded tab tapped mid-load): the page the player sees
        assertTrue(AuthStateTracker.counts(inFront = true, startedInFront = false))
        assertTrue(AuthStateTracker.counts(inFront = true, startedInFront = null))
    }

    @Test
    fun aReportFromAVisitStartedInFrontCountsAfterAQuickSwitchOfTab() {
        // Review of #593: signed out from the ☰ sheet, then Community tapped before the signed-out page connected - the
        // report comes from a hidden tab now, but the player started it: dropping it left every tab on the old account
        assertTrue(AuthStateTracker.counts(inFront = false, startedInFront = true))
    }

    @Test
    fun aPageTheAppLoadedInAHiddenTabByItselfDoesNotCount() {
        // TabPreload / a tab starting over: maybe requested before a sign-in finished - its late guest report would
        // flip the state back and start every tab over again
        assertFalse(AuthStateTracker.counts(inFront = false, startedInFront = false))
        // A restored tab, no visit seen in this activity yet
        assertFalse(AuthStateTracker.counts(inFront = false, startedInFront = null))
    }

    @Test
    fun aDroppedLateGuestReportLeavesTheSignInStanding() {
        // Cold start by a sign-in link: the preloaded tabs were requested as a guest, the tab in front signed in
        AuthStateTracker.record(signedIn = false)
        assertTrue(AuthStateTracker.record(signedIn = true, account = "player-a"))
        // The preloaded tab's guest page connects afterwards, hidden, loaded by the app: not recorded
        if (AuthStateTracker.counts(inFront = false, startedInFront = false)) AuthStateTracker.record(signedIn = false)
        // The next page in front reports the real state: no change, no second start-over
        assertFalse(AuthStateTracker.record(signedIn = true, account = "player-a"))
    }
}
