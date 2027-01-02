package com.myspeedpuzzling.app

import dev.hotwire.core.turbo.errors.HttpError
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class ConnectionReturnTest {
    @Test
    fun onlyFailuresAConnectionCanFixTryAgainByThemselves() {
        assertTrue(ConnectionReturn.retries(ErrorKind.OFFLINE))
        assertTrue(ConnectionReturn.retries(ErrorKind.TIMEOUT))
        // A missing or refused page, a server error, anything else: the player decides
        assertFalse(ConnectionReturn.retries(ErrorKind.NOT_FOUND))
        assertFalse(ConnectionReturn.retries(ErrorKind.FORBIDDEN))
        assertFalse(ConnectionReturn.retries(ErrorKind.SERVER))
        // Slow as it is: no load by itself on top
        assertFalse(ConnectionReturn.retries(ErrorKind.SLOW))
        assertFalse(ConnectionReturn.retries(ErrorKind.GENERIC))
        assertFalse(ConnectionReturn.retries(null))
    }

    @Test
    fun aVisitWithoutAnyAnswerIsNoConnection() {
        // Turbo's status 0: the request never got an answer (a tap or pull to refresh after the phone went offline)
        assertTrue(ErrorKind.of(statusCode = 0, isTimeout = false, isNetwork = false) == ErrorKind.OFFLINE)
        // Hotwire Android 1.4.1 hands it on as WebError.Unknown's code
        assertTrue(ErrorKind.of(statusCode = -1, isTimeout = false, isNetwork = false) == ErrorKind.OFFLINE)
        assertTrue(ErrorKind.of(statusCode = null, isTimeout = false, isNetwork = true) == ErrorKind.OFFLINE)
        assertTrue(ErrorKind.of(statusCode = null, isTimeout = true, isNetwork = false) == ErrorKind.TIMEOUT)
        assertTrue(ErrorKind.of(statusCode = 500, isTimeout = false, isNetwork = false) == ErrorKind.SERVER)
        assertTrue(ErrorKind.of(statusCode = null, isTimeout = false, isNetwork = false) == ErrorKind.GENERIC)
    }

    /** The website gives a visit up with this status (assets/native_visit_limit.js) */
    @Test
    fun aSlowServerIsAKindOfItsOwn() {
        fun kind(statusCode: Int) = ErrorKind.of(statusCode, isTimeout = false, isNetwork = false)
        assertTrue(kind(599) == ErrorKind.SLOW)
        // As Hotwire hands it on
        assertTrue(ErrorKind.of(HttpError.from(599)) == ErrorKind.SLOW)
        assertTrue(kind(504) == ErrorKind.SERVER)
        assertTrue(kind(598) == ErrorKind.SERVER)
    }

    @Test
    fun aPageTriesAgainOnlyOnItsErrorScreenOnlineAndOnceAtATime() {
        assertTrue(ConnectionReturn.shouldRetry(showsError = true, kind = ErrorKind.OFFLINE, retrying = false, online = true))
        // A page on screen, a try already running, still offline, a kind it never retries
        assertFalse(ConnectionReturn.shouldRetry(showsError = false, kind = ErrorKind.OFFLINE, retrying = false, online = true))
        assertFalse(ConnectionReturn.shouldRetry(showsError = true, kind = ErrorKind.OFFLINE, retrying = true, online = true))
        assertFalse(ConnectionReturn.shouldRetry(showsError = true, kind = ErrorKind.OFFLINE, retrying = false, online = false))
        assertFalse(ConnectionReturn.shouldRetry(showsError = true, kind = ErrorKind.SERVER, retrying = false, online = true))
    }

    @Test
    fun onlineMeansAnInternetNetworkTheSystemChecked() {
        assertTrue(ConnectionReturn.isOnline(hasInternet = true, validated = true))
        // A captive portal or a Wi-Fi without a way out
        assertFalse(ConnectionReturn.isOnline(hasInternet = true, validated = false))
        assertFalse(ConnectionReturn.isOnline(hasInternet = false, validated = false))
    }

    @Test
    fun theConnectionComesBackOnlyAfterItWasGone() {
        val state = ConnectionReturn.State()
        // The first report after registering is the starting point - the foreground has its own occasion
        assertFalse(state.report(true))
        assertFalse(state.report(true))
        assertFalse(state.report(false))
        assertTrue(state.report(true))
        // Capabilities reported again while online: no second try
        assertFalse(state.report(true))
    }

    @Test
    fun offlineAtTheStartThenOnlineIsAReturn() {
        val state = ConnectionReturn.State()
        assertFalse(state.report(false))
        assertTrue(state.report(true))
    }

    @Test
    fun resetForgetsTheLastState() {
        val state = ConnectionReturn.State()
        state.report(false)
        state.reset()
        assertFalse(state.report(true))
    }
}
