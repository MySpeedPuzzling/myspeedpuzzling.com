package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.DeadScroll.Drag
import com.myspeedpuzzling.app.DeadScroll.Step
import com.myspeedpuzzling.app.DeadScroll.Watch
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class DeadScrollTest {
    private val min = 100f

    @Test
    fun aDragUpOnAPageThatStoodStillIsDead() {
        // A drag up after a drag that left the page where it was - "can't scroll down"
        assertEquals(Drag.DEAD, DeadScroll.classify(dx = 10f, dy = -400f, minPx = min, lastDragStart = 0, dragStart = 0))
        assertEquals(Drag.DEAD, DeadScroll.classify(dx = 0f, dy = -400f, minPx = min, lastDragStart = 900, dragStart = 900))
        // The page moved since the last drag, either way: it scrolls
        assertEquals(Drag.LIVE, DeadScroll.classify(dx = 0f, dy = -400f, minPx = min, lastDragStart = 0, dragStart = 380))
        assertEquals(Drag.LIVE, DeadScroll.classify(dx = 0f, dy = 400f, minPx = min, lastDragStart = 900, dragStart = 500))
    }

    @Test
    fun tapsSidewaysSwipesAndDragsDownAreNoDeadDrags() {
        assertEquals(Drag.NONE, DeadScroll.classify(dx = 0f, dy = -30f, minPx = min, lastDragStart = 0, dragStart = 0))
        // A strip swiped sideways that drifts up a little
        assertEquals(Drag.NONE, DeadScroll.classify(dx = 500f, dy = -150f, minPx = min, lastDragStart = 0, dragStart = 0))
        // Pull-to-refresh at the top: a vertical drag (the next one's "before") that tells nothing
        assertEquals(Drag.DOWN, DeadScroll.classify(dx = 0f, dy = 400f, minPx = min, lastDragStart = 0, dragStart = 0))
        val watch = Watch()
        assertEquals(Step.NOTHING, watch.drag(Drag.DOWN, 0))
        assertEquals(Step.NOTHING, watch.drag(Drag.NONE, 1))
        assertFalse(watch.probed)
    }

    @Test
    fun theFirstDragOfAPageNeverProbes() {
        // Every page's first drag, up or down: nothing to compare with - no script goes into a page just for being touched
        assertEquals(Drag.FIRST, DeadScroll.classify(dx = 10f, dy = -400f, minPx = min, lastDragStart = null, dragStart = 0))
        assertEquals(Drag.FIRST, DeadScroll.classify(dx = 0f, dy = 400f, minPx = min, lastDragStart = null, dragStart = 0))
        val watch = Watch()
        assertEquals(Step.NOTHING, watch.drag(Drag.FIRST, 0))
        assertFalse(watch.probed)
        // Only a second drag that found the page where the first left it
        assertEquals(Step.PROBE, watch.drag(Drag.DEAD, 1_000))
        // A new page: its first drag is FIRST again (the Tracker forgets the last drag's start)
        watch.newPage()
        assertEquals(Step.NOTHING, watch.drag(Drag.FIRST, 2_000))
        assertFalse(watch.probed)
    }

    @Test
    fun theFirstDeadDragProbesTheThirdChecksOnce() {
        val watch = Watch()
        assertEquals(Step.PROBE, watch.drag(Drag.DEAD, 0))
        assertEquals(Step.NOTHING, watch.drag(Drag.DEAD, 1_000))
        assertEquals(Step.CHECK, watch.drag(Drag.DEAD, 2_000))
        // While the page answers, nothing more is asked
        assertEquals(Step.NOTHING, watch.drag(Drag.DEAD, 2_500))
        watch.checked(report = true)
        assertTrue(watch.settled)
        repeat(5) { assertEquals(Step.NOTHING, watch.drag(Drag.DEAD, 3_000L + it)) }
    }

    @Test
    fun aPageThatScrollsInBetweenOrSlowDragsNeverAdd() {
        val watch = Watch()
        watch.drag(Drag.DEAD, 0)
        watch.drag(Drag.DEAD, 1_000)
        // It moved: the dead ones were its end
        watch.drag(Drag.LIVE, 2_000)
        assertEquals(Step.NOTHING, watch.drag(Drag.DEAD, 3_000))
        // 30 s apart: never three in the window
        val slow = Watch()
        slow.drag(Drag.DEAD, 0)
        assertEquals(Step.NOTHING, slow.drag(Drag.DEAD, 31_000))
        assertEquals(Step.NOTHING, slow.drag(Drag.DEAD, 62_000))
        assertEquals(Step.NOTHING, slow.drag(Drag.DEAD, 70_000))
        // Three within 30 s
        assertEquals(Step.CHECK, slow.drag(Drag.DEAD, 75_000))
    }

    @Test
    fun aCheckWithoutReportWaitsForNewDragsAndGivesUpAfterThree() {
        val watch = Watch()
        var now = 0L
        fun dead(): Step = watch.drag(Drag.DEAD, now).also { now += 500 }
        assertEquals(Step.PROBE, dead())
        repeat(DeadScroll.MAX_CHECKS) { round ->
            val steps = List(if (round == 0) 2 else 3) { dead() }
            // Every later check zeroes the page's counter first
            if (round > 0) assertEquals(Step.PROBE, steps.first())
            assertEquals(Step.CHECK, steps.last())
            assertFalse(watch.settled)
            watch.checked(report = false)
        }
        assertTrue(watch.settled)
        assertEquals(listOf(Step.NOTHING, Step.NOTHING, Step.NOTHING), List(3) { dead() })
    }

    @Test
    fun aNewPageStartsAfresh() {
        val watch = Watch()
        watch.drag(Drag.DEAD, 0)
        watch.drag(Drag.DEAD, 100)
        watch.newPage()
        assertEquals(Step.PROBE, watch.drag(Drag.DEAD, 200))
    }

    @Test
    fun aScreenThatGaveUpIsAskedAgainOnItsNextPage() {
        // A tab's first screen lives the whole app run: three checks that could not judge (an inner scroller moved)
        // must not make it silent for every later page of the tab
        val watch = Watch()
        var now = 0L
        fun dead(): Step = watch.drag(Drag.DEAD, now).also { now += 500 }
        dead()
        repeat(DeadScroll.MAX_CHECKS) {
            while (dead() != Step.CHECK) Unit
            watch.checked(report = false)
        }
        assertTrue(watch.settled)
        watch.newPage()
        assertFalse(watch.settled)
        assertEquals(0, watch.checks)
        assertEquals(Step.PROBE, dead())
        dead()
        assertEquals(Step.CHECK, dead())
    }

    @Test
    fun checksAtThePagesEndOrUnderAnOverlayNeverUseUpTheScreen() {
        // The player flicks at the end of a long page or inside a modal again and again: the screen stays watched
        val watch = Watch()
        var now = 0L
        fun dead(): Step = watch.drag(Drag.DEAD, now).also { now += 500 }
        repeat(10) {
            while (dead() != Step.CHECK) Unit
            watch.checked(report = false, counts = false)
        }
        assertFalse(watch.settled)
        // The real lock after all of it is still checked
        while (dead() != Step.CHECK) Unit
        watch.checked(report = true)
        assertTrue(watch.settled)
    }

    @Test
    fun onlyAJudgedPageUsesUpACheck() {
        assertTrue(DeadScroll.countsAsCheck(DeadScroll.parse(answer(probeScroll = 4))))
        assertTrue(DeadScroll.countsAsCheck(DeadScroll.parse(answer(held = 1))))
        assertTrue(DeadScroll.countsAsCheck(null))
        // Its end, a short page, a modal or a sheet open
        assertFalse(DeadScroll.countsAsCheck(DeadScroll.parse(answer(scrollY = 1475))))
        assertFalse(DeadScroll.countsAsCheck(DeadScroll.parse(answer(scrollHeight = 760))))
        assertFalse(DeadScroll.countsAsCheck(DeadScroll.parse(answer(overlays = "modal"))))
        assertFalse(DeadScroll.countsAsCheck(DeadScroll.parse(answer(overlays = "offcanvas"))))
    }

    @Test
    fun theProbeCountsOnlyScrollsUnderTheFinger() {
        // A list or the page moved by a script while a stream renders is not an inner scroller the finger moved
        assertTrue(DeadScroll.PROBE_SCRIPT.contains("e.target!==document&&(down>0||Date.now()-up<1000)"))
    }

    private fun answer(
        scrollHeight: Int = 2186,
        innerHeight: Int = 711,
        scrollY: Int = 0,
        overlays: String = "",
        probeScroll: Int? = 0,
        held: Int = 0,
        htmlStyle: String = "",
    ): String {
        val facts = JSONObject()
            .put("html_class", "native-app platform-android lg-on")
            .put("body_class", "")
            .put("html_style", htmlStyle)
            .put("body_style", "")
            .put("html_computed", "hidden/auto/static")
            .put("body_computed", "visible/auto/static")
            .put("scroll_height", scrollHeight)
            .put("inner_height", innerHeight)
            .put("scroll_y", scrollY)
            .put("overlays", overlays)
            .put("probe", probeScroll?.let { JSONObject().put("start", 2).put("move", 17).put("prevented", 0).put("cancel", 0).put("end", 2).put("scroll", it).put("held", held) } ?: JSONObject.NULL)
        // evaluateJavascript answers a JSON-encoded string
        return JSONObject.quote(facts.toString())
    }

    @Test
    fun theTestersPageIsReported() {
        // The emulator's numbers: html.lg-on left by a viewer, 2186 px page in a 711 px window, touches seen, no scroll
        val facts = DeadScroll.parse(answer())
        assertNotNull(facts)
        assertTrue(DeadScroll.worthReport(facts!!))
        assertEquals("page saw touches", DeadScroll.touchVerdict(facts.probe))
    }

    @Test
    fun shortPagesTheEndOpenOverlaysAndInnerScrollersAreNot() {
        assertFalse(DeadScroll.worthReport(DeadScroll.parse(answer(scrollHeight = 760))!!))
        assertFalse(DeadScroll.worthReport(DeadScroll.parse(answer(scrollY = 1475))!!))
        assertFalse(DeadScroll.worthReport(DeadScroll.parse(answer(overlays = "modal"))!!))
        assertFalse(DeadScroll.worthReport(DeadScroll.parse(answer(overlays = "viewer"))!!))
        assertFalse(DeadScroll.worthReport(DeadScroll.parse(answer(probeScroll = 4))!!))
        // The Events country sheet (its own deliberate lock), a chart, a drag handle
        assertFalse(DeadScroll.worthReport(DeadScroll.parse(answer(overlays = "sheet"))!!))
        assertFalse(DeadScroll.worthReport(DeadScroll.parse(answer(held = 1))!!))
        // No probe answer (a new document since): still a page that did not move
        assertTrue(DeadScroll.worthReport(DeadScroll.parse(answer(probeScroll = null))!!))
    }

    @Test
    fun neverUnderTheBackScreenshotOrTheLoadingView() {
        // The shared WebView may still hold the previous page: the player sees another one
        val facts = DeadScroll.parse(answer())!!
        assertTrue(DeadScroll.worthReport(facts, screenshotShown = false, progressShown = false))
        assertFalse(DeadScroll.worthReport(facts, screenshotShown = true, progressShown = false))
        assertFalse(DeadScroll.worthReport(facts, screenshotShown = false, progressShown = true))
    }

    @Test
    fun anUnusableAnswerIsNoFacts() {
        assertNull(DeadScroll.parse(null))
        assertNull(DeadScroll.parse("null"))
        assertNull(DeadScroll.parse("\"not json\""))
    }

    @Test
    fun whereTheTouchesWent() {
        assertEquals("page saw no touch", DeadScroll.touchVerdict(DeadScroll.Probe(0, 0, 0, 0, 0, 0)))
        assertEquals("page prevented", DeadScroll.touchVerdict(DeadScroll.Probe(2, 9, 3, 0, 2, 0)))
        assertEquals("cancelled", DeadScroll.touchVerdict(DeadScroll.Probe(2, 9, 0, 1, 1, 0)))
        assertEquals("no probe", DeadScroll.touchVerdict(null))
    }

    @Test
    fun theEventCarriesThePagesShapeAndNoUrl() {
        val facts = DeadScroll.parse(answer(htmlStyle = "background: url(https://myspeedpuzzling.com/x.png)"))!!
        val event = DeadScroll.event(
            DeadScroll.Report(
                path = "/en/puzzle",
                tab = "puzzles",
                facts = facts,
                screenshotShown = false,
                progressShown = false,
                webView = "self",
                pageStage = "page finished 40 s ago",
                appInFront = true,
            )
        )
        assertEquals("Page does not scroll", event.message?.message)
        assertEquals(io.sentry.SentryLevel.WARNING, event.level)
        // Grouped by the lock's shape, not per page
        assertEquals(listOf("page-does-not-scroll", "hidden/visible", "page saw touches"), event.fingerprints)
        assertEquals("hidden/visible", event.getTag("scroll.overflow"))
        assertEquals("false", event.getTag("scroll.screenshot"))
        @Suppress("UNCHECKED_CAST")
        val context = event.contexts["dead_scroll"] as Map<String, Any?>
        assertEquals("native-app platform-android lg-on", context["html_class"])
        assertEquals(2186, context["scroll_height"])
        assertEquals("start 2, move 17, prevented 0, cancel 0, end 2, scroll 0, held 0", context["touches"])
        assertEquals("page finished 40 s ago", context["page_stage"])
        // The page script cuts url(...); a URL that still comes is cut in beforeSend (CrashReporting: contexts' maps)
        assertFalse(ReportScrubber.scrubValue(context).toString().contains("myspeedpuzzling.com"))
    }
}
