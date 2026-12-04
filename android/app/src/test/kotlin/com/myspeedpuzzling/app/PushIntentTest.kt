package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class PushIntentTest {
    private val alias = PushNotifications.OPEN_ALIAS
    private val conversation = "/en/messages/018d0003-0000-0000-0000-000000000001"

    @Test
    fun aTapOnOurOwnNotificationOpensItsPage() {
        assertEquals(conversation, PushNotifications.openablePath(alias, conversation))
        assertEquals("/ja/パズル/018d0003-0000-0000-0000-000000000001", PushNotifications.openablePath(alias, "/ja/パズル/018d0003-0000-0000-0000-000000000001"))
    }

    @Test
    fun anotherAppsIntentToMainActivityOpensNothing() {
        // MainActivity is exported (launcher, links); only the non-exported alias carries a push path
        assertNull(PushNotifications.openablePath("com.myspeedpuzzling.app.MainActivity", conversation))
        assertNull(PushNotifications.openablePath(null, conversation))
    }

    @Test
    fun neverSignsOutNorOpensSignInLinksOrTheShellsEndpoints() {
        listOf(
            "/logout",
            "/logout?x=1",
            "/LOGOUT",
            "/en/../logout",
            "/en/./../logout",
            "/%6Cogout",
            "/en%2F..%2Flogout",
            "/app-logout",
            "/login-link/check?user=a&expires=1&hash=b",
            "/native/auth/google/start?challenge=x",
            "/native/after-sign-in",
            "/native/tab/home",
        ).forEach { path -> assertNull(path, PushNotifications.openablePath(alias, path)) }
    }

    @Test
    fun onlyAPathOnOurSite() {
        assertNull(PushNotifications.openablePath(alias, "https://evil.example.com/"))
        assertNull(PushNotifications.openablePath(alias, "//evil.example.com/"))
        assertNull(PushNotifications.openablePath(alias, "/en/%5C%5Cevil"))
        assertNull(PushNotifications.openablePath(alias, "/en/%E0%A4%A"))
        assertNull(PushNotifications.openablePath(alias, null))
    }
}
