package com.myspeedpuzzling.app

import java.util.Date
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The blocked check (BlockCheck.kt, docs/features/mobile-apps/native-chrome.md "Blocked by the site's protection").
 * Bodies are shaped like the pages each layer answers with; reasons are made up - the shell never knows the real ones.
 * Mirrors ios/MySpeedPuzzlingTests/BlockCheckTests.swift.
 */
class BlockCheckTest {
    private val sitePage = """
        <!DOCTYPE html><html><head><meta name="turbo-cache-control" content="no-cache"></head>
        <body><h1>You do not have access</h1></body></html>
    """.trimIndent()
    private val banPage = """
        <!DOCTYPE html><html lang="en"><head><style>.ip{font:15px/1.4 ui-monospace}:root{--x:#fe696a}</style></head>
        <body><h1>Sorry - your connection was blocked</h1><span class="ip">203.0.113.7</span>
        <a href="mailto:support@myspeedpuzzling.com?subject=Blocked">support@myspeedpuzzling.com</a></body></html>
    """.trimIndent()
    private val captchaPage = """
        <!DOCTYPE html><html lang="en"><head><style>body{font-size:15px;line-height:1.6}</style></head><body>
        <h1>Sorry to bother you!</h1><form action="" method="POST" id="captcha-form">
        <div class="cf-turnstile" data-sitekey="0x0000" data-callback="captchaCallback"></div></form>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script></body></html>
    """.trimIndent()

    private fun botPage(widget: String) = """
        <!DOCTYPE html><html><body><h1>Quick check</h1>$widget
        <details><summary>Details</summary><div><span>Reason:</span> made up</div><div><span>IP:</span> 2001:db8::42</div></details>
        </body></html>
    """.trimIndent()

    // When to check

    @Test
    fun onlyARefusalOrAPageWithoutTurboIsChecked() {
        assertTrue(BlockClassifier.shouldProbe(403, turboMissing = false))
        assertTrue(BlockClassifier.shouldProbe(401, turboMissing = false))
        assertTrue(BlockClassifier.shouldProbe(null, turboMissing = true))
        assertFalse(BlockClassifier.shouldProbe(404, turboMissing = false))
        assertFalse(BlockClassifier.shouldProbe(500, turboMissing = false))
        // A slow server (native_visit_limit.js): not one more request for the page
        assertFalse(BlockClassifier.shouldProbe(599, turboMissing = false))
        assertNull(BlockClassifier.limitReport(599))
        assertFalse(BlockClassifier.shouldProbe(null, turboMissing = false))
        // A limit says so by itself - another request would only add to it
        assertFalse(BlockClassifier.shouldProbe(429, turboMissing = false))
        assertEquals(BlockKind.LIMITED, BlockClassifier.limitReport(429)?.kind)
        assertNull(BlockClassifier.limitReport(403))
    }

    // Edge ban (CrowdSec)

    @Test
    fun theEdgeBanPageIsABanWithItsAddress() {
        val report = BlockClassifier.classify(403, mapOf("content-type" to "text/html"), banPage)
        assertEquals(BlockReport(BlockKind.BANNED, null, "203.0.113.7", 403), report)
    }

    @Test
    fun theRemediationHeaderDecidesBeforeThePage() {
        assertEquals(BlockKind.BANNED, BlockClassifier.classify(403, mapOf("x-msp-remediation" to "ban"), "")?.kind)
        assertEquals(BlockKind.CAPTCHA, BlockClassifier.classify(200, mapOf("x-msp-remediation" to "captcha"), "")?.kind)
        // After a solve the bouncer redirects with "solved-captcha": that is not a block
        assertNull(BlockClassifier.classify(302, mapOf("x-msp-remediation" to "solved-captcha"), ""))
    }

    // Edge check page (CrowdSec captcha, HTTP 200)

    @Test
    fun theCheckPageIsACaptchaAndCanBeVerified() {
        val report = BlockClassifier.classify(200, emptyMap(), captchaPage)
        assertEquals(BlockKind.CAPTCHA, report?.kind)
        assertNull(report?.ip)
        assertTrue(report!!.kind.canVerify)
    }

    @Test
    fun aSitePageWithATurnstileFormIsNotACaptcha() {
        val newsletter = sitePage.replace("</body>", "<div class=\"cf-turnstile\"></div></body>")
        assertNull(BlockClassifier.classify(200, emptyMap(), newsletter))
    }

    // The site's bot protection (X-Blocked-Reason)

    @Test
    fun aBotProtectionPageWithAWidgetIsAChallenge() {
        val report = BlockClassifier.classify(
            403, mapOf("x-blocked-reason" to "made_up_reason"), botPage("<div class=\"cf-turnstile\" data-sitekey=\"x\"></div>")
        )
        assertEquals(BlockReport(BlockKind.CHALLENGE, "made_up_reason", "2001:db8::42", 403), report)
    }

    @Test
    fun aBotProtectionPageWithoutAWidgetIsABlock() {
        val report = BlockClassifier.classify(403, mapOf("x-blocked-reason" to "another_one"), botPage(""))
        assertEquals(BlockKind.BLOCKED, report?.kind)
        assertFalse(report!!.kind.canVerify)
        assertEquals("another_one", report.reason)
    }

    @Test
    fun aBotProtectionLimitIsALimit() {
        val report = BlockClassifier.classify(429, mapOf("x-blocked-reason" to "made_up_limit"), botPage(""))
        assertEquals(BlockKind.LIMITED, report?.kind)
        assertEquals("made_up_limit", report?.reason)
    }

    @Test
    fun aReasonThatIsNotAShortTokenIsDropped() {
        val report = BlockClassifier.classify(403, mapOf("x-blocked-reason" to "<script>alert(1)</script>"), "")
        assertEquals(BlockKind.BLOCKED, report?.kind)
        assertNull(report?.reason)
    }

    // Not a block

    @Test
    fun theSitesOwnRefusalStaysNotAvailable() {
        assertNull(BlockClassifier.classify(403, mapOf("content-type" to "text/html"), sitePage))
    }

    @Test
    fun aPageThatLoadsFineIsNotABlock() {
        assertNull(BlockClassifier.classify(200, emptyMap(), sitePage))
        assertNull(BlockClassifier.classify(302, mapOf("location" to "/en/"), ""))
        assertNull(BlockClassifier.classify(403, emptyMap(), "Forbidden"))
    }

    @Test
    fun aPlainLimitFromTheEdgeIsALimit() {
        assertEquals(BlockKind.LIMITED, BlockClassifier.classify(429, emptyMap(), "Too Many Requests")?.kind)
    }

    // Address

    @Test
    fun theAddressComesOnlyFromTheVisibleText() {
        assertNull(BlockClassifier.publicAddress("<style>a{color:#1.2.3.4}</style><p>No address here 12:30:45</p>"))
        assertNull(BlockClassifier.publicAddress("<p>999.1.1.1</p>"))
        assertEquals("198.51.100.23", BlockClassifier.publicAddress("<p>IP: <b>198.51.100.23</b></p>"))
        assertEquals("2001:db8:0:0::1", BlockClassifier.publicAddress("<p>2001:DB8:0:0::1</p>"))
    }

    @Test
    fun ipv6IsValidatedLikeAnAddress() {
        assertTrue(BlockClassifier.isIpv6("2001:db8::42"))
        assertTrue(BlockClassifier.isIpv6("2001:db8:0:0:0:0:0:1"))
        assertFalse(BlockClassifier.isIpv6("12:30:45"))
        assertFalse(BlockClassifier.isIpv6("1::2::3"))
        assertFalse(BlockClassifier.isIpv6("2001:db8:0:0:0:0:0:0:1"))
    }

    // The extra request

    @Test
    fun theCheckAsksForThePageWithoutItsQuery() {
        val base = "https://myspeedpuzzling.com"
        assertEquals(
            "https://myspeedpuzzling.com/en/login-link",
            BlockClassifier.probeUrl("https://myspeedpuzzling.com/en/login-link?token=secret#x", base)
        )
        assertEquals("http://localhost:8080/native/tab/home", BlockClassifier.probeUrl("http://localhost:8080/native/tab/home", "http://localhost:8080"))
        assertEquals(base, BlockClassifier.probeUrl("https://example.com/x", base))
        assertEquals(base, BlockClassifier.probeUrl(null, base))
    }

    @Test
    fun acceptLanguageListsTheDevicesLanguages() {
        assertEquals("cs-CZ, en-US;q=0.9", BlockClassifier.acceptLanguage(listOf("cs-CZ", "en-US")))
        assertEquals("en", BlockClassifier.acceptLanguage(emptyList()))
    }

    // Support mail

    @Test
    fun theMailCarriesTheDetailsEncodedForMailto() {
        val details = SupportMail.details(
            BlockReport(BlockKind.CAPTCHA, null, null, 200), "https://myspeedpuzzling.com/en/puzzles?q=1",
            "Android", "1.0.0 (1152)", Date(0)
        )
        assertEquals("App: Android 1.0.0 (1152)\nBlock: captcha\nStatus: 200\nPage: /en/puzzles\nTime: 1970-01-01T00:00:00Z", details)

        val uri = SupportMail.uri("Blocked app", "Hi & thanks", "IP: 1.2.3.4")
        assertTrue(uri.startsWith("mailto:support@myspeedpuzzling.com?subject=Blocked%20app&body="))
        assertTrue(uri.contains("Hi%20%26%20thanks%0A%0AIP%3A%201.2.3.4"))
        assertFalse(uri.contains("+"))
        assertEquals("%C4%8C", SupportMail.encode("Č"))
    }

    @Test
    fun theMailNeverCarriesALinksSecret() {
        assertEquals("/en/compete/…", SupportMail.redactedPath("/en/compete/AbC123xyz"))
        assertEquals("/compete/…/…/…", SupportMail.redactedPath("/compete/AbC123xyz/round/2"))
        assertEquals("/cs/soutezit/…", SupportMail.redactedPath("/cs/soutezit/AbC123xyz"))
        assertEquals("/en/claim/…", SupportMail.redactedPath("/en/claim/k3y"))
        assertEquals("/display/…", SupportMail.redactedPath("/display/abc"))
        assertEquals("/en/puzzle/…", SupportMail.redactedPath("/en/puzzle/018d0003-0000-0000-0000-000000000001"))
        assertEquals("/en/x/…", SupportMail.redactedPath("/en/x/aB3_dE5-gH7iJ9kL1mN3"))
        assertEquals("/en/puzzles", SupportMail.redactedPath("/en/puzzles"))
        assertEquals("/native/tab/home", SupportMail.redactedPath("/native/tab/home"))

        val details = SupportMail.details(
            null, "https://myspeedpuzzling.com/en/compete/S3cretT0ken?x=1", "Android", "1", Date(0)
        )
        assertTrue(details.contains("Page: /en/compete/…"))
        assertFalse(details.contains("S3cretT0ken"))
    }

    // Verify

    @Test
    fun verifyStaysOnTheSite() {
        val site = "https://myspeedpuzzling.com"
        assertTrue(VerifyPolicy.staysInside("https://myspeedpuzzling.com/en/puzzles", site))
        assertTrue(VerifyPolicy.staysInside("about:blank", site))
        assertFalse(VerifyPolicy.staysInside("https://evil.example/", site))
        assertFalse(VerifyPolicy.staysInside("mailto:support@myspeedpuzzling.com", site))
        assertFalse(VerifyPolicy.staysInside("http://myspeedpuzzling.com/", site))
    }

    @Test
    fun onlyChecksAPersonCanPassOfferVerify() {
        assertTrue(BlockKind.CAPTCHA.canVerify)
        assertTrue(BlockKind.CHALLENGE.canVerify)
        assertFalse(BlockKind.BANNED.canVerify)
        assertFalse(BlockKind.BLOCKED.canVerify)
        assertFalse(BlockKind.LIMITED.canVerify)
    }
}
