package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class SocialSignInUrlsTest {
    private val challenge = "A".repeat(43)

    @Test
    fun startUrlIsBuiltOnTheAppsOwnSite() {
        assertEquals(
            "https://myspeedpuzzling.com/native/auth/google/start?challenge=$challenge&return=%2Fen%2Fmarketplace",
            SocialSignInUrls.startUrl("https://myspeedpuzzling.com/", "google", challenge, "/en/marketplace")
        )
    }

    @Test
    fun unknownProviderOrMalformedChallengeOpensNothing() {
        assertNull(SocialSignInUrls.startUrl("https://myspeedpuzzling.com", "evil.example.com", challenge, null))
        assertNull(SocialSignInUrls.startUrl("https://myspeedpuzzling.com", "google", "short", null))
        assertNull(SocialSignInUrls.startUrl("https://myspeedpuzzling.com", "google", "$challenge&x=1", null))
    }

    @Test
    fun offSiteReturnIsDropped() {
        assertEquals(
            "https://myspeedpuzzling.com/native/auth/apple/start?challenge=$challenge",
            SocialSignInUrls.startUrl("https://myspeedpuzzling.com", "apple", challenge, "//evil.example.com")
        )
    }

    @Test
    fun callbackPassesOnOnlyAWellFormedTokenOrCode() {
        val token = "a".repeat(64)
        assertEquals(SocialSignInUrls.Reply(token = token), SocialSignInUrls.replyFor("com.myspeedpuzzling.app:/native-auth?token=$token"))
        assertEquals(
            SocialSignInUrls.Reply(error = "provider_cancelled"),
            SocialSignInUrls.replyFor("com.myspeedpuzzling.app:/native-auth?error=provider_cancelled&provider=google")
        )
        assertEquals(
            SocialSignInUrls.Reply(error = "provider_error"),
            SocialSignInUrls.replyFor("com.myspeedpuzzling.app:/native-auth?error=%3Cscript%3E")
        )
        assertNull(SocialSignInUrls.replyFor("https://evil.example.com/?token=$token"))
    }

    @Test
    fun theHttpsCallbackIsAskedForOnlyWhenThePageWantsItAndTheBrowserCanCatchIt() {
        assertEquals("myspeedpuzzling.com", SocialSignInUrls.httpsCallbackHost("https", "https://myspeedpuzzling.com", authTabSupported = true))
        assertNull(SocialSignInUrls.httpsCallbackHost("https", "https://myspeedpuzzling.com", authTabSupported = false))
        assertNull(SocialSignInUrls.httpsCallbackHost("scheme", "https://myspeedpuzzling.com", authTabSupported = true))
        assertNull(SocialSignInUrls.httpsCallbackHost(null, "https://myspeedpuzzling.com", authTabSupported = true))
        assertNull(SocialSignInUrls.httpsCallbackHost("https", "http://localhost:8080", authTabSupported = true))

        assertEquals(
            "https://myspeedpuzzling.com/native/auth/google/start?challenge=$challenge&callback=https",
            SocialSignInUrls.startUrl("https://myspeedpuzzling.com", "google", challenge, null, httpsCallback = true)
        )
    }

    @Test
    fun theHttpsCallbackIsReadOnlyFromOurHostAndPath() {
        val token = "b".repeat(64)
        assertEquals(
            SocialSignInUrls.Reply(token = token),
            SocialSignInUrls.replyFor("https://myspeedpuzzling.com/native/auth/callback?token=$token", "myspeedpuzzling.com")
        )
        assertNull(SocialSignInUrls.replyFor("https://myspeedpuzzling.com/native/auth/callbackx?token=$token", "myspeedpuzzling.com"))
        assertNull(SocialSignInUrls.replyFor("https://evil.example.com/native/auth/callback?token=$token", "myspeedpuzzling.com"))
        assertNull(SocialSignInUrls.replyFor("https://myspeedpuzzling.com/native/auth/callback?token=$token"))
    }

    @Test
    fun malformedEscapesAreNoSignInResultAndNeverThrow() {
        for (uri in listOf(
            "com.myspeedpuzzling.app:/x?a=%",
            "com.myspeedpuzzling.app:/native-auth?token=%zz",
            "com.myspeedpuzzling.app:/native-auth?%=1",
        )) {
            assertEquals(SocialSignInUrls.Reply(error = "provider_error"), SocialSignInUrls.replyFor(uri))
        }
    }
}
