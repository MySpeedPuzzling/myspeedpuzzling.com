package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class IncomingLinksTest {
    private val id = "018f0d2c-6a4e-7b3c-9d2e-1f2a3b4c5d6e"

    @Test
    fun aLinkOpensTheSamePathOnTheAppsOwnSite() {
        assertEquals(
            "http://localhost:8080/en/puzzle/$id?return=%2Fen%2Fhub",
            IncomingLinks.appUrl("https://myspeedpuzzling.com/en/puzzle/$id?return=%2Fen%2Fhub#top", "myspeedpuzzling.com", "http://localhost:8080")
        )
        // Percent-encoded Japanese paths stay encoded
        assertEquals(
            "https://myspeedpuzzling.com/ja/%E3%83%91%E3%82%BA%E3%83%AB/$id",
            IncomingLinks.appUrl("https://myspeedpuzzling.com/ja/%E3%83%91%E3%82%BA%E3%83%AB/$id", "myspeedpuzzling.com", "https://myspeedpuzzling.com/")
        )
    }

    @Test
    fun foreignHostsSchemesAndTheAppsMachineryAreNotOpened() {
        assertNull(IncomingLinks.appUrl("https://evil.example.com/en/puzzle/$id", "myspeedpuzzling.com", "https://myspeedpuzzling.com"))
        assertNull(IncomingLinks.appUrl("http://myspeedpuzzling.com/en/puzzle/$id", "myspeedpuzzling.com", "https://myspeedpuzzling.com"))
        assertNull(IncomingLinks.appUrl("https://myspeedpuzzling.com/native/auth/callback?token=x", "myspeedpuzzling.com", "https://myspeedpuzzling.com"))
        assertNull(IncomingLinks.appUrl("https://myspeedpuzzling.com/native/tab/home", "myspeedpuzzling.com", "https://myspeedpuzzling.com"))
        assertNull(IncomingLinks.appUrl("not a url", "myspeedpuzzling.com", "https://myspeedpuzzling.com"))
    }

    @Test
    fun aSignInLinkNeverTravelsToAnotherHost() {
        val link = "https://myspeedpuzzling.com/login-link/check?user=u&expires=1&hash=h"
        assertNull(IncomingLinks.appUrl(link, "myspeedpuzzling.com", "http://localhost:8080"))
        assertEquals(link, IncomingLinks.appUrl(link, "myspeedpuzzling.com", "https://myspeedpuzzling.com"))
    }

    @Test
    fun aConfirmationOrResetLinkNeverTravelsToAnotherHost() {
        for (link in listOf(
            "https://myspeedpuzzling.com/verify-email?token=abc.def",
            "https://myspeedpuzzling.com/password-reset/" + "a".repeat(64),
            "https://myspeedpuzzling.com/delete-account/" + "a".repeat(64),
            "https://myspeedpuzzling.com/s/" + "a".repeat(32),
        )) {
            assertNull(IncomingLinks.appUrl(link, "myspeedpuzzling.com", "http://localhost:8080"))
            assertEquals(link, IncomingLinks.appUrl(link, "myspeedpuzzling.com", "https://myspeedpuzzling.com"))
        }
    }

    @Test
    fun onlyTheFourQuickActionsExist() {
        assertEquals("https://myspeedpuzzling.com/native/shortcut/scan", IncomingLinks.shortcutUrl("scan", "https://myspeedpuzzling.com/"))
        assertNull(IncomingLinks.shortcutUrl("../membership", "https://myspeedpuzzling.com"))
    }
}
