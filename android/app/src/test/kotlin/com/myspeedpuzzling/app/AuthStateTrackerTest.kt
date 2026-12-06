package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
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
        assertTrue(AuthStateTracker.counts(inFront = true, appLoadedHidden = false))
        // A preloaded tab tapped while its page still loads: the page the player sees
        assertTrue(AuthStateTracker.counts(inFront = true, appLoadedHidden = true))
    }

    @Test
    fun aPlayersPageCountsAfterAQuickSwitchOfTab() {
        // Review of #593: signed out from the ☰ sheet (or signed in from the sheet), then Community tapped before the
        // page after it connected - the report comes from a hidden tab now, but not from a load the app started there
        // by itself: dropping it left every tab on the old account
        assertTrue(AuthStateTracker.counts(inFront = false, appLoadedHidden = false))
    }

    @Test
    fun aPageTheAppLoadedInAHiddenTabByItselfDoesNotCount() {
        // TabPreload / a tab starting over: maybe requested before a sign-in finished - its late guest report would
        // flip the state back and start every tab over again
        assertFalse(AuthStateTracker.counts(inFront = false, appLoadedHidden = true))
    }

    @Test
    fun aSwitchOfAccountIsToldApartFromASignInOrOut() {
        assertEquals(AuthStateTracker.Change.NONE, AuthStateTracker.recordChange(signedIn = true, account = "player-a"))
        // The e-mailed link of another address: signed in before and after
        assertEquals(AuthStateTracker.Change.SWITCHED_ACCOUNT, AuthStateTracker.recordChange(signedIn = true, account = "player-b"))
        assertEquals(AuthStateTracker.Change.NONE, AuthStateTracker.recordChange(signedIn = true, account = "player-b"))
        assertEquals(AuthStateTracker.Change.SIGNED_IN_OR_OUT, AuthStateTracker.recordChange(signedIn = false))
        assertEquals(AuthStateTracker.Change.SIGNED_IN_OR_OUT, AuthStateTracker.recordChange(signedIn = true, account = "player-a"))
    }

    @Test
    fun aDroppedLateGuestReportLeavesTheSignInStanding() {
        // Cold start by a sign-in link: the preloaded tabs were requested as a guest, the tab in front signed in
        AuthStateTracker.record(signedIn = false)
        assertTrue(AuthStateTracker.record(signedIn = true, account = "player-a"))
        // The preloaded tab's guest page connects afterwards, hidden, loaded by the app: not recorded
        if (AuthStateTracker.counts(inFront = false, appLoadedHidden = true)) AuthStateTracker.record(signedIn = false)
        // The next page in front reports the real state: no change, no second start-over
        assertFalse(AuthStateTracker.record(signedIn = true, account = "player-a"))
    }
}
