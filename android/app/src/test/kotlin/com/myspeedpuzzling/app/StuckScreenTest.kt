package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.StuckScreen.Progress
import com.myspeedpuzzling.app.StuckScreen.Tick
import com.myspeedpuzzling.app.StuckScreen.Watch
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class StuckScreenTest {
    /** Ticks every second from [from] for [seconds] seconds; the tick results */
    private fun Watch.run(from: Long, seconds: Int, inFront: Boolean): List<Tick> =
        (0..seconds).map { tick(from + it * 1_000L, inFront) }

    @Test
    fun aScreenInFrontWithoutAPageFiresOnceAfter30Seconds() {
        val watch = Watch()
        val ticks = watch.run(from = 0, seconds = 35, inFront = true)
        assertEquals(Tick.WAIT, ticks[29])
        assertEquals(Tick.FIRE, ticks[30])
        // Once per screen
        assertEquals(1, ticks.count { it == Tick.FIRE })
        assertEquals(Tick.DONE, ticks[35])
    }

    @Test
    fun aSlowLoadThatRendersStaysSilent() {
        val watch = Watch()
        watch.run(from = 0, seconds = 27, inFront = true)
        watch.progressed(Progress.VISIT_STARTED)
        assertTrue(watch.settle())
        assertEquals(Tick.DONE, watch.tick(45_000, inFront = true))
    }

    @Test
    fun hiddenTabsPreloadsAndPagesUnderASheetNeverCount() {
        // A hidden or preloaded tab's screen, a page under a sheet, a native screen over it: not in front
        val watch = Watch()
        val ticks = watch.run(from = 0, seconds = 120, inFront = false)
        assertFalse(ticks.contains(Tick.FIRE))
        assertEquals(0L, watch.waitedMs)
    }

    @Test
    fun timeInTheBackgroundDoesNotCount() {
        val watch = Watch()
        watch.run(from = 0, seconds = 25, inFront = true)
        // Home key: the screen stops, no ticks for a minute
        watch.pause()
        // Back: 25 s counted so far, the minute away is not
        assertEquals(Tick.WAIT, watch.tick(85_000, inFront = true))
        assertEquals(25_000L, watch.waitedMs)
        val ticks = (1..6).map { watch.tick(85_000L + it * 1_000L, inFront = true) }
        assertEquals(Tick.FIRE, ticks[4])
    }

    @Test
    fun selectingTheTabStartsTheCount() {
        // Preloaded hidden for a while, then selected: only the time in front counts
        val watch = Watch()
        watch.run(from = 0, seconds = 30, inFront = false)
        val ticks = watch.run(from = 31_000, seconds = 31, inFront = true)
        assertEquals(Tick.WAIT, ticks[29])
        assertEquals(Tick.FIRE, ticks[30])
    }

    @Test
    fun anErrorScreenOrLeavingSettlesIt() {
        val watch = Watch()
        watch.run(from = 0, seconds = 5, inFront = true)
        assertTrue(watch.settle())
        // Settled once: a later settle (the screen going away after its error) says nothing new
        assertFalse(watch.settle())
        assertEquals(Tick.DONE, watch.tick(60_000, inFront = true))
    }

    @Test
    fun progressOnlyMovesForward() {
        val watch = Watch()
        assertEquals(Progress.NEVER_STARTED, watch.progress)
        watch.progressed(Progress.COLD_BOOT_STARTED)
        watch.progressed(Progress.PAGE_LOADED)
        watch.progressed(Progress.VISIT_STARTED)
        assertEquals(Progress.PAGE_LOADED, watch.progress)
    }

    /** Turbo says it for a failed request too: never "finished" */
    @Test
    fun aRequestThatEndedIsNotCalledFinished() {
        val watch = Watch()
        watch.progressed(Progress.VISIT_STARTED)
        watch.progressed(Progress.REQUEST_ENDED)
        assertEquals(Progress.REQUEST_ENDED, watch.progress)
        assertEquals(listOf("screen-stuck", "request ended, not rendered"), StuckScreen.fingerprint("/en/puzzle", watch.progress))
    }

    @Test
    fun theEventSaysWhereThePageItselfStopped() {
        val event = StuckScreen.event(
            StuckScreen.Report(
                path = "/en/puzzle/:id",
                tab = "home",
                progress = Progress.VISIT_STARTED,
                secondsWaited = 15,
                webView = "self",
                sessionReady = false,
                lastProposal = null,
                pageStage = "page started 14 s ago",
            )
        )
        // Groupable without the seconds; the context keeps them
        assertEquals("page started", event.getTag("screen.page"))
        @Suppress("UNCHECKED_CAST")
        assertEquals("page started 14 s ago", (event.contexts["stuck_screen"] as Map<String, Any>)["page_stage"])
    }

    @Test
    fun theEventCarriesTheFactsAndGroupsByHowFarTheVisitGot() {
        val event = StuckScreen.event(
            StuckScreen.Report(
                path = "/en/puzzle/:id",
                tab = "puzzles",
                progress = Progress.NEVER_STARTED,
                secondsWaited = 15,
                webView = "stopped_screen",
                sessionReady = true,
                lastProposal = null,
            )
        )
        assertEquals("Screen stuck without a page", event.message?.message)
        assertEquals(io.sentry.SentryLevel.WARNING, event.level)
        assertEquals(listOf("screen-stuck", "never started"), event.fingerprints)
        assertEquals("/en/puzzle/:id", event.getTag("screen.path"))
        assertEquals("never started", event.getTag("screen.visit"))
        @Suppress("UNCHECKED_CAST")
        val context = event.contexts.get("stuck_screen") as Map<String, Any?>
        assertEquals(15L, context["seconds_waited"])
        assertEquals("stopped_screen", context["webview"])
        assertEquals(true, context["session_ready"])
    }

    @Test
    fun theWelcomePageOfTheStoresRobotsStaysAnIssueOfItsOwn() {
        assertEquals(listOf("screen-stuck", "/native/en/welcome"), StuckScreen.fingerprint("/native/en/welcome", Progress.VISIT_STARTED))
        assertEquals(listOf("screen-stuck", "visit started"), StuckScreen.fingerprint("/en/puzzle", Progress.VISIT_STARTED))
        assertEquals(listOf("screen-stuck", "visit started"), StuckScreen.fingerprint("/ja/puzzle", Progress.VISIT_STARTED))
    }
}
