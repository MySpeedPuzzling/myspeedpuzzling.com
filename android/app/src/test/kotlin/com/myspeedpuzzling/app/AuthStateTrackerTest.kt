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
}
