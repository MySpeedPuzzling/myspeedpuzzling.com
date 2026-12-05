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
    fun aHiddenTabsLateReportFlipsNothing() {
        // Cold start by a sign-in link: the preloaded tabs were requested as a guest, the tab in front signed in
        AuthStateTracker.record(signedIn = false)
        assertTrue(AuthStateTracker.record(signedIn = true, account = "player-a"))
        // A hidden tab's guest page connects afterwards: not heard at all, so no "signed out" restart
        assertFalse(AuthStateTracker.counts(inFront = false))
        assertTrue(AuthStateTracker.counts(inFront = true))
        // The next page in front still reports the real state - no change
        assertFalse(AuthStateTracker.record(signedIn = true, account = "player-a"))
    }
}
