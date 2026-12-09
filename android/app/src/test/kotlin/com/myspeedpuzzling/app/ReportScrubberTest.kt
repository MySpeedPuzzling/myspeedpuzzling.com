package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Test

class ReportScrubberTest {
    private val uuid = "0190a3c4-7e21-7b3a-9f10-3c2d4e5f6a7b"

    @Test
    fun aUrlBecomesItsPathTemplate() {
        assertEquals("/en/puzzle/:id", ReportScrubber.pathTemplate("https://myspeedpuzzling.com/en/puzzle/$uuid"))
        assertEquals("/en/puzzle/:id", ReportScrubber.pathTemplate("https://myspeedpuzzling.com/en/puzzle/$uuid?tab=times#top"))
        assertEquals("/native/tab/home", ReportScrubber.pathTemplate("https://sandbox.myspeedpuzzling.com:443/native/tab/home"))
        assertEquals("/", ReportScrubber.pathTemplate("https://myspeedpuzzling.com"))
        assertEquals("/", ReportScrubber.pathTemplate("https://user:password@myspeedpuzzling.com/"))
        assertEquals("/en/player/:id/collection/:id", ReportScrubber.pathTemplate("/en/player/$uuid/collection/${uuid.uppercase()}"))
        assertEquals("/en/events/:id", ReportScrubber.pathTemplate("http://localhost:8080/en/events/12345"))
        assertEquals("", ReportScrubber.pathTemplate(null))
    }

    @Test
    fun ticketsTokensAndCodesNeverSurvive() {
        // The signed-in system browser ticket (single use, but still a session for 60 s)
        assertEquals("/native/browser/t/:id", ReportScrubber.pathTemplate("https://myspeedpuzzling.com/native/browser/t/q8Xk2mZ0pL9vR3sT7uW1yA"))
        // The social sign-in hand-off through the app's scheme
        assertEquals("/native-auth", ReportScrubber.pathTemplate("com.myspeedpuzzling.app:/native-auth?token=9f8e7d6c5b4a39281706f5e4d3c2b1a0"))
        // Password reset / sign-in link tokens (hex), a gallery link (Base58), a pairing code (base64url)
        assertEquals("/en/reset-password/:id", ReportScrubber.pathTemplate("/en/reset-password/a1b2c3d4e5f60718293a4b5c6d7e8f90"))
        assertEquals("/g/:id", ReportScrubber.pathTemplate("/g/3mJr7AoUXx2Wqd9KvGzT1b"))
        assertEquals("/en/wjpf/:id", ReportScrubber.pathTemplate("/en/wjpf/Zm9vYmFyLWJhel9xdXV4"))
        // A long letters-only run is a token, not a word
        assertEquals("/x/:id", ReportScrubber.pathTemplate("/x/abcdefghijklmnopqrstuvwxyzabcdef"))
        // An e-mail address in a path
        assertEquals("/en/players/:id", ReportScrubber.pathTemplate("/en/players/jane.doe@example.com"))
        // Percent-encoded and mixed case
        assertEquals("/en/search/:id", ReportScrubber.pathTemplate("/en/search/Jan%20Doe"))
    }

    @Test
    fun theReturnUrlGoesWithTheQuery() {
        assertEquals(
            "/en/sign-in",
            ReportScrubber.pathTemplate("https://myspeedpuzzling.com/en/sign-in?return=%2Fen%2Fplayer%2F$uuid&return_title=Jane")
        )
    }

    @Test
    fun freeTextKeepsItsWordsAndLosesEveryUrlAndSecret() {
        assertEquals(
            "Visit failed: /en/puzzle/:id",
            ReportScrubber.scrub("Visit failed: https://myspeedpuzzling.com/en/puzzle/$uuid?return=/en/player/$uuid")
        )
        assertEquals(
            "Cannot open /native-auth",
            ReportScrubber.scrub("Cannot open com.myspeedpuzzling.app:/native-auth?token=abcDEF123456ghiJKL789")
        )
        assertEquals("loading /native/browser/t/:id failed", ReportScrubber.scrub("loading /native/browser/t/AbCdEf123456 failed"))
        assertEquals("mail to [email] bounced", ReportScrubber.scrub("mail to jane.doe+msp@example.co.uk bounced"))
        assertEquals("player :id not found", ReportScrubber.scrub("player $uuid not found"))
        assertEquals("token=:id, return=:id", ReportScrubber.scrub("token=s3cr3t, return=%2Fen%2Fmembership"))
        assertEquals("phone :id", ReportScrubber.scrub("phone 420123456789"))
    }

    @Test
    fun pushTokensAreCut() {
        // An FCM registration token: two long runs around a colon
        val fcm = "dQw4w9WgXcQ:APA91bHPRgkF3JUikC4ENAHEeMrd41Zxv3hVZjC9KtT8OvPVGJ-hQMRKRrZuJAEcl7B338qju59zJMjw2DELjzEvxwYv7hH5Ynpc1ODQ0aT4U4OFEeco8ohsN5PjL1iC2dNtk2BAokeMCg2ZXKqpc8FXKmhX94kIxQ"
        val scrubbed = ReportScrubber.scrub("push token $fcm registered")!!
        assertFalse(scrubbed, scrubbed.contains("APA91b"))
        assertFalse(scrubbed, scrubbed.contains("dQw4w9WgXcQ"))
        assertEquals("push token :id registered", scrubbed)
    }

    @Test
    fun technicalTextStaysReadable() {
        // What a crash, an ANR or a Hotwire failure says must stay as it is
        val texts = listOf(
            "You must call setGraph() before calling getGraph()",
            "dev.hotwire.navigation.navigator.NavigatorRule.destinationFor",
            "Application Not Responding for at least 5000 ms.",
            "Index 5 out of bounds for length 3",
            "Visit dropped: navigator 'community' has no navigation graph",
            "net::ERR_CONNECTION_REFUSED",
            "Screen stuck without a page",
        )
        texts.forEach { assertEquals(it, ReportScrubber.scrub(it)) }
    }

    @Test
    fun scrubbingIsIdempotent() {
        val inputs = listOf(
            "https://myspeedpuzzling.com/en/puzzle/$uuid?x=1",
            "token=abc123 at /native/browser/t/Xy12 for jane@example.com",
            "/en/puzzle/:id",
        )
        inputs.forEach { input ->
            val once = ReportScrubber.scrub(input)
            assertEquals(once, ReportScrubber.scrub(once))
        }
        assertEquals("/en/puzzle/:id", ReportScrubber.pathTemplate("/en/puzzle/:id"))
    }

    @Test
    fun nestedValuesAreWalked() {
        val value = ReportScrubber.scrubValue(mapOf("url" to "https://myspeedpuzzling.com/g/3mJr7AoUXx2Wqd9KvGzT1b", "status" to 404, "list" to listOf("a@b.cz")))
        assertEquals(mapOf("url" to "/g/:id", "status" to 404, "list" to listOf("[email]")), value)
    }

    @Test
    fun hostsWithoutSchemeEncodedUrlsAndOddSeparatorsAreCut() {
        assertEquals("failed: /en/reset-password/:id", ReportScrubber.scrub("failed: myspeedpuzzling.com/en/reset-password/a1b2c3d4e5f60718293a4b5c6d7e8f90"))
        assertEquals("open :id", ReportScrubber.scrub("open https%3A%2F%2Fmyspeedpuzzling.com%2Fnative%2Fbrowser%2Ft%2Fq8Xk2mZ0pL9vR3sT7uW1yA"))
        assertEquals("a|/native/browser/t/:id", ReportScrubber.scrub("a|/native/browser/t/q8Xk2mZ0pL9vR3sT7uW1yA"))
        assertEquals("x;/en/puzzle/:id", ReportScrubber.scrub("x;/en/puzzle/0190a3c4-7e21-7b3a-9f10-3c2d4e5f6a7b"))
        assertEquals("pwd=:id sig=:id otp=:id token2=:id", ReportScrubber.scrub("pwd=hunter sig=abc otp=xyz token2=abc"))
        assertEquals("code :id", ReportScrubber.scrub("code 482913"))
        assertEquals("?code=:id&x=1", ReportScrubber.scrub("?code=482913&x=1"))
        assertEquals("errorCode=-6 Code=-1001 Code=42", ReportScrubber.scrub("errorCode=-6 Code=-1001 Code=42"))
        assertEquals(mapOf("[email]" to "x"), ReportScrubber.scrubValue(mapOf("someone@example.com" to "x")))
    }
}
