package com.myspeedpuzzling.app

import io.sentry.Breadcrumb
import io.sentry.JsonSerializer
import io.sentry.SentryEvent
import io.sentry.SentryOptions
import io.sentry.protocol.Message
import io.sentry.protocol.Request
import io.sentry.protocol.SentryException
import io.sentry.protocol.SentryThread
import io.sentry.protocol.User
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.StringWriter

/**
 * The beforeSend / beforeBreadcrumb adapter on real SDK objects: a marker secret (a ticket URL, a sign-in token, an
 * e-mail address, a push token) in every field that can carry text - after the hooks, the serialized event must not
 * contain any of them.
 */
class ReportScrubbingTest {
    private val ticketUrl = "https://myspeedpuzzling.com/native/browser/t/TICKETq8Xk2mZ0pL9vR3sT7"
    private val signInUrl = "com.myspeedpuzzling.app:/native-auth?token=SIGNINtoken9f8e7d6c5b4a3928"
    private val email = "marker.person@example.com"
    private val pushToken = "PUSHdQw4w9WgXcQ:APA91bHPRgkF3JUikC4ENAHEeMrd41Zxv3hVZjC9KtT8OvPVGJ-hQMRKRrZuJAEcl7B338qju59z"
    private val returnUrl = "https://myspeedpuzzling.com/en/sign-in?return=%2Fen%2FRETURNsecret"
    private val markers = listOf("TICKET", "SIGNIN", "marker.person", "PUSH", "APA91b", "RETURN", "myspeedpuzzling.com", "?", "token=SIGN")

    private fun dirty(i: Int): String = listOf(ticketUrl, signInUrl, email, pushToken, returnUrl)[i % 5] + " and " + returnUrl

    private fun dirtyBreadcrumb(i: Int) = Breadcrumb().apply {
        message = "visit ${dirty(i)}"
        category = "app.visit"
        setData("url", dirty(i + 1))
        setData("nested", mapOf("to" to dirty(i + 2), "list" to listOf(dirty(i + 3))))
    }

    @Test
    fun noMarkerSurvivesInAnyField() {
        val event = SentryEvent().apply {
            message = Message().apply {
                message = "message ${dirty(0)}"
                formatted = "formatted ${dirty(1)}"
                params = listOf(dirty(2), dirty(3))
            }
            exceptions = listOf(SentryException().apply {
                type = "IllegalStateException"
                value = "failed at ${dirty(4)}"
            })
            threads = listOf(SentryThread().apply { name = "OkHttp ${dirty(0)}" })
            transaction = dirty(1)
            fingerprints = listOf("screen-stuck", dirty(2))
            setTag("url", dirty(3))
            setExtra("where", dirty(4))
            setExtra("deep", mapOf("a" to listOf(dirty(0))))
            contexts.put("stuck_screen", mapOf("path" to dirty(1)))
            request = Request().apply { url = dirty(2) }
            serverName = "host ${dirty(3)}"
            user = User().apply {
                id = "installation-id-1"
                email = this@ReportScrubbingTest.email
                ipAddress = "10.1.2.3"
                username = "marker.person"
            }
            breadcrumbs = mutableListOf(dirtyBreadcrumb(0), dirtyBreadcrumb(1))
        }

        val scrubbed = ReportScrubbing.event(event)
        val writer = StringWriter()
        JsonSerializer(SentryOptions()).serialize(scrubbed, writer)
        val json = writer.toString()

        markers.forEach { marker -> assertFalse("'$marker' left in $json", json.contains(marker)) }
        assertFalse(json, json.contains("10.1.2.3"))
        // What stays: the installation id, the words, the path templates
        assertEquals("installation-id-1", scrubbed.user?.id)
        assertNull(scrubbed.user?.ipAddress)
        // An empty geo: Sentry adds no location of its own
        assertEquals(0, listOfNotNull(scrubbed.user?.geo?.city, scrubbed.user?.geo?.countryCode, scrubbed.user?.geo?.region).size)
        assertNotNull(scrubbed.user?.geo)
        assertTrue(json, json.contains("/native/browser/t/:id"))
        assertEquals("failed at /en/sign-in and /en/sign-in", scrubbed.exceptions?.first()?.value)
        assertEquals("message /native/browser/t/:id and /en/sign-in", scrubbed.message?.message)
    }

    @Test
    fun breadcrumbsAreScrubbedAndHttpOnesDropped() {
        val crumb = ReportScrubbing.breadcrumb(dirtyBreadcrumb(0))!!
        val writer = StringWriter()
        JsonSerializer(SentryOptions()).serialize(crumb, writer)
        markers.forEach { marker -> assertFalse("'$marker' left in $writer", writer.toString().contains(marker)) }
        assertEquals("visit /native/browser/t/:id and /en/sign-in", crumb.message)
        assertEquals("/native-auth and /en/sign-in", crumb.getData("url"))

        assertNull(ReportScrubbing.breadcrumb(Breadcrumb.http(ticketUrl, "GET", 200)))
        assertNull(ReportScrubbing.breadcrumb(Breadcrumb().apply { category = "http" }))
    }

    @Test
    fun noUserStaysNoUser() {
        assertNull(ReportScrubbing.event(SentryEvent()).user?.id)
        assertNotNull(ReportScrubbing.event(SentryEvent()).user?.geo)
    }
}
