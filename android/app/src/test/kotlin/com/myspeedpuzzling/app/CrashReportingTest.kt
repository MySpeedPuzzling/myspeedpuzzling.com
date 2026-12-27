package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class CrashReportingTest {
    @Test
    fun theEnvironmentIsTheSiteTheBuildShows() {
        assertEquals("production", CrashReporting.environment("https://myspeedpuzzling.com"))
        assertEquals("production", CrashReporting.environment("https://www.myspeedpuzzling.com/"))
        assertEquals("sandbox", CrashReporting.environment("https://sandbox.myspeedpuzzling.com"))
        assertEquals("development", CrashReporting.environment("http://localhost:8080"))
        assertEquals("development", CrashReporting.environment("http://10.0.2.2:8085"))
    }

    @Test
    fun theRenderProcessLineIsRecognised() {
        // Hotwire's Session.logEvent line: the event name padded, then the session's attributes
        val line = "onRenderProcessGone                 [session: home, didCrash: true]"
        assertTrue(RenderProcessWatch.isRenderProcessGone(line))
        assertEquals(true, RenderProcessWatch.didCrash(line))
        assertEquals(false, RenderProcessWatch.didCrash("onRenderProcessGone [didCrash: false]"))
        assertNull(RenderProcessWatch.didCrash("onRenderProcessGone"))
        assertFalse(RenderProcessWatch.isRenderProcessGone("visitProposedToLocation [location: /x]"))
    }

    @Test
    fun oneRendererDeathIsOneEvent() {
        // Every tab's WebView hears the same death: the first one reports
        // A page's loading stages come out of Hotwire's log with the tab and safe attributes only - never the location
        assertEquals(
            Triple("home", "page started", null),
            RenderProcessWatch.pageStage("onPageStarted ........ [session: home, location: https://myspeedpuzzling.com/en/puzzle/1?x=secret]"),
        )
        assertEquals(
            Triple("puzzles", "page finished", "progress: 70"),
            RenderProcessWatch.pageStage("onPageFinished ..... [session: puzzles, location: https://myspeedpuzzling.com/en/puzzle, progress: 70]"),
        )
        assertEquals(
            Triple("home", "turbo ready", "isReady: false"),
            RenderProcessWatch.pageStage("turboIsReady ............... [session: home, isReady: false]"),
        )
        assertEquals(null, RenderProcessWatch.pageStage("visitProposedToLocation .. [session: home, location: https://x]"))
        // An end for memory in the background, or heard of right on the return, is a breadcrumb only; a crash, or an end
        // under the player's eyes, is an event
        assertFalse(RenderProcessWatch.isWorthAnEvent(didCrash = false, inFrontForMs = null))
        assertFalse(RenderProcessWatch.isWorthAnEvent(didCrash = null, inFrontForMs = null))
        assertFalse(RenderProcessWatch.isWorthAnEvent(didCrash = false, inFrontForMs = 115))
        assertTrue(RenderProcessWatch.isWorthAnEvent(didCrash = true, inFrontForMs = null))
        assertTrue(RenderProcessWatch.isWorthAnEvent(didCrash = true, inFrontForMs = 60))
        assertTrue(RenderProcessWatch.isWorthAnEvent(didCrash = false, inFrontForMs = RenderProcessWatch.SETTLED_IN_FRONT_MS))
        assertTrue(RenderProcessWatch.shouldReport(now = 1_000, lastReportedAt = null))
        assertFalse(RenderProcessWatch.shouldReport(now = 1_200, lastReportedAt = 1_000))
        assertTrue(RenderProcessWatch.shouldReport(now = 1_000 + RenderProcessWatch.DEDUPE_MS, lastReportedAt = 1_000))
    }

    @Test
    fun onlyTheTimeSinceTheLastReturnCounts() {
        RenderProcessWatch.cameToFront(now = 1_000)
        assertEquals(9_000L, RenderProcessWatch.timeInFront(now = 10_000))
        RenderProcessWatch.leftFront()
        assertNull(RenderProcessWatch.timeInFront(now = 11_000))
        RenderProcessWatch.cameToFront(now = 60_000)
        assertEquals(60L, RenderProcessWatch.timeInFront(now = 60_060))
        RenderProcessWatch.leftFront()
    }

    @Test
    fun visitBreadcrumbsCarryOnlyThePathTemplate() {
        val crumb = ShellTrail.visit(
            "visit started",
            "puzzles",
            "https://myspeedpuzzling.com/en/puzzle/0190a3c4-7e21-7b3a-9f10-3c2d4e5f6a7b?return=/en/x",
            "status" to 404,
        )
        assertEquals("app.visit", crumb.category)
        assertEquals("navigation", crumb.type)
        assertEquals("/en/puzzle/:id", crumb.getData("path"))
        assertEquals("puzzles", crumb.getData("tab"))
        assertEquals(404, crumb.getData("status"))
    }
}
