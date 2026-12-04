package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** R3-2: a cancelled https sign-in switches the app run to the custom scheme only while the server accepts it */
class SocialSignInSchemeFallbackTest {
    private val cancelled = SocialSignInUrls.Reply(cancelled = true)

    @Test
    fun aCancelWithTheFallbackOffKeepsHttpsForTheNextTap() {
        val latched = SocialSignInUrls.latchesScheme(cancelled, wasHttps = true, schemeFallback = false)
        assertFalse(latched)
        // The next start: the page asks for https, the browser has Auth Tab, nothing latched -> https again
        assertEquals(
            "myspeedpuzzling.com",
            SocialSignInUrls.httpsCallbackHost("https", "https://myspeedpuzzling.com", authTabSupported = true && !latched)
        )
    }

    @Test
    fun aCancelWithTheFallbackOnOrUnknownUsesTheSchemeForTheRun() {
        // On: our "did not reach the app" page closed looks like a cancel - the scheme makes the next attempt work
        assertTrue(SocialSignInUrls.latchesScheme(cancelled, wasHttps = true, schemeFallback = true))
        // A page from before the field: as before
        assertTrue(SocialSignInUrls.latchesScheme(cancelled, wasHttps = true, schemeFallback = null))
    }

    @Test
    fun onlyACancelledHttpsAttemptLatches() {
        assertFalse(SocialSignInUrls.latchesScheme(cancelled, wasHttps = false, schemeFallback = true))
        assertFalse(SocialSignInUrls.latchesScheme(SocialSignInUrls.Reply(token = "t"), wasHttps = true, schemeFallback = true))
        assertFalse(SocialSignInUrls.latchesScheme(SocialSignInUrls.Reply(error = "provider_error"), wasHttps = true, schemeFallback = null))
    }

    @Test
    fun aFailedVerificationRetriesWithTheSchemeOnlyWhereAllowed() {
        assertTrue(SocialSignInUrls.schemeFallbackAllowed(true))
        assertTrue(SocialSignInUrls.schemeFallbackAllowed(null))
        assertFalse(SocialSignInUrls.schemeFallbackAllowed(false))
    }
}
