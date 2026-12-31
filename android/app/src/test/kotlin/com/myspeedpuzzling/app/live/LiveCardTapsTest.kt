package com.myspeedpuzzling.app.live

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** A tap of the tile, the quick action or the card's button is handed to the right page, once (lock-screen.md) */
class LiveCardTapsTest {
    private var now = 1_000_000L
    private val taps = LiveCardTaps { now }

    @Test
    fun aStartWaitsUntilItsPageIsOpened() {
        taps.start(now, "add")
        assertNull("the page that happened to be open", taps.waitingFor(PAGE, "add"))
        taps.startSent()
        assertNull("another tab", taps.waitingFor(PAGE, "profile"))
        assertEquals("start", taps.waitingFor("https://x.test/en/stopwatch", "add")?.action)
    }

    @Test
    fun aStartIsNotForThePageInBetweenOfTheRedirect() {
        taps.start(now, "add")
        taps.startSent()
        assertNull(taps.waitingFor("https://x.test/native/shortcut/stopwatch", "add"))
        assertNull(taps.waitingFor(null, "add"))
        assertNotNull(taps.waitingFor("https://x.test/en/stopwatch", "add"))
        assertNotNull("one is running: the page decides", taps.waitingFor(PAGE, "add"))
    }

    @Test
    fun aTapIsHandedOutOnce() {
        taps.start(now, "add")
        taps.startSent()
        val tap = taps.waitingFor(PAGE, "add")!!
        assertNotNull("not taken before the page has it", taps.waitingFor(PAGE, "add"))
        taps.given(tap)
        assertNull(taps.waitingFor(PAGE, "add"))
    }

    @Test
    fun aContinueGoesOnlyToThePageOfTheCard() {
        taps.`continue`("stopwatch-1", now, PATH)
        assertNull(taps.waitingFor("https://x.test/en/stopwatch", "add"))
        assertNull(taps.waitingFor(null, "add"))
        assertEquals("stopwatch-1", taps.waitingFor(PAGE, "add")?.id)
    }

    @Test
    fun afterTenMinutesItIsTooOld() {
        taps.`continue`("stopwatch-1", now, PATH)
        now += LiveCardTaps.FRESH_MS
        assertNotNull(taps.waitingFor(PAGE, "add"))
        now += 1
        assertNull(taps.waitingFor(PAGE, "add"))
    }

    @Test
    fun aMomentInTheFutureIsNone() {
        taps.`continue`("stopwatch-1", now + 1, PATH)
        assertNull(taps.waitingFor(PAGE, "add"))
    }

    @Test
    fun signingInForgetsAContinueButNotAStart() {
        taps.`continue`("stopwatch-1", now, PATH)
        taps.forgetContinue()
        assertNull(taps.waitingFor(PAGE, "add"))
        taps.start(now, "add")
        taps.startSent()
        taps.forgetContinue()
        assertNotNull(taps.waitingFor(PAGE, "add"))
    }

    @Test
    fun thePageOfTheCardIsKnownInAnyLanguageByItsId() {
        assertTrue(LiveCardTaps.leadsTo(PATH, PAGE))
        assertTrue(LiveCardTaps.leadsTo(PATH, "$PAGE?from=card"))
        assertTrue(LiveCardTaps.leadsTo(PATH, "https://x.test/stopky/$ID"))
        assertFalse(LiveCardTaps.leadsTo(PATH, "https://x.test/en/stopwatch/018d0003-0000-0000-0000-000000000002"))
        assertFalse(LiveCardTaps.leadsTo("/en/round/2", "https://x.test/en/puzzle/2"))
    }

    @Test
    fun theAnswerIsTheContracts() {
        val nothing = JSONObject(LiveCardTaps.answer(allowed = false, tap = null))
        assertFalse(nothing.getBoolean("allowed"))
        assertTrue(nothing.isNull("tap"))

        val start = JSONObject(LiveCardTaps.answer(true, LiveCardTaps.Tap("start", null, 5L, "add", null)))
        assertTrue(start.getBoolean("allowed"))
        assertEquals("start", start.getJSONObject("tap").getString("action"))
        assertTrue(start.getJSONObject("tap").has("id") && start.getJSONObject("tap").isNull("id"))
        assertEquals(5L, start.getJSONObject("tap").getLong("atMs"))

        // The page reads the answer to `tap` as the tap itself, on the iPhone too
        val alone = JSONObject(LiveCardTaps.answer(LiveCardTaps.Tap("continue", "stopwatch-1", 5L, null, PATH)))
        assertEquals(setOf("action", "id", "atMs"), alone.keys().asSequence().toSet())
        assertEquals("continue", alone.getString("action"))
    }

    private companion object {
        const val ID = "018d0003-0000-0000-0000-000000000001"
        const val PATH = "/en/stopwatch/$ID"
        const val PAGE = "https://x.test$PATH"
    }
}
