package com.myspeedpuzzling.app.live

import com.myspeedpuzzling.app.PushNotifications
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import javax.xml.parsers.DocumentBuilderFactory

/** The card's format (docs/features/mobile-apps/lock-screen.md "The card") and what the notification shows of it */
class LiveCardTest {
    @Test
    fun theContractsExampleIsRead() {
        // From the document itself: an example changed there and not understood here fails
        val document = generateSequence(File("").absoluteFile) { it.parentFile }
            .map { File(it, "docs/features/mobile-apps/lock-screen.md") }.first { it.exists() }.readText()
        val example = document.substringAfter("### The card").substringAfter("```json").substringBefore("```")
        val card = LiveCard.parse(example)!!

        assertEquals("stopwatch-<uuid>", card.id)
        assertEquals(LiveCardKind.STOPWATCH, card.kind)
        assertEquals(2L, card.rev)
        assertEquals("Autumn Market, 1000 pieces", card.title)
        assertEquals(LiveCardSide("Running", null, LiveCardClock(down = false, atMs = 1_798_700_000_000)), card.left)
        assertEquals(LiveCardSide("Your best", "1:21:05", null), card.right)
        assertEquals(LiveCardProgress(1_798_700_000_000, 1_798_704_865_000), card.progress)
        assertEquals("Open", card.button)
        assertEquals(LiveCardAction.OPEN, card.action)
        assertEquals("/en/stopwatch/<uuid>", card.path)
        assertEquals(LiveCardLine("Autumn Market", "Your best: 1:21:05"), card.line)
        assertNull(card.goneAtMs)
    }

    @Test
    fun whatIsKeptReadsBackTheSame() {
        val card = LiveCard.parse("""{"v":1,"id":"a","kind":"round","rev":7,"title":"T","someday":{"x":1}}""")!!
        assertEquals(card, LiveCard.parse(card.json))
        assertTrue("someday" in card.json)
    }

    @Test
    fun missingAndNullOptionalFieldsAreFine() {
        val card = LiveCard.parse("""{"v":1,"id":"a","kind":"round","rev":1,"title":"T","left":null,"right":null,"progress":null,"note":null,"button":null,"line":null,"goneAtMs":null}""")!!
        assertNull(card.left)
        assertNull(card.progress)
        assertNull(card.button)
        assertNull(card.line)
        assertEquals("T", LiveCardFace.of(card, 0)!!.title)
        assertNull(LiveCardFace.of(card, 0)!!.text)
    }

    @Test
    fun aCardTheAppCannotShowIsNone() {
        assertNull(LiveCard.parse(null))
        assertNull(LiveCard.parse("nonsense"))
        assertNull(LiveCard.parse("""{"v":2,"id":"a","kind":"round","rev":1,"title":"T"}"""))
        assertNull(LiveCard.parse("""{"v":1,"id":"a","kind":"parade","rev":1,"title":"T"}"""))
        assertNull(LiveCard.parse("""{"v":1,"kind":"round","rev":1,"title":"T"}"""))
        assertNull(LiveCard.parse("""{"v":1,"id":"a","kind":"round","title":"T"}"""))
        assertNull(LiveCard.parse("""{"v":1,"id":"a","kind":"round","rev":1,"title":null}"""))
    }

    /** The eight moments of the approved drawing: what stands in the chip */
    @Test
    fun theClockOfEveryMomentOfTheDrawing() {
        val now = 1_000_000_000L
        fun chip(left: String, right: String?): Any? = LiveCardFace.of(card(left = left, right = right), now)!!.let { it.clock ?: it.still }
        val up = """{"label":"l","clock":{"mode":"up","atMs":${now - 5000}}}"""
        val down = """{"label":"l","clock":{"mode":"down","atMs":${now + 5000}}}"""
        fun text(words: String) = """{"label":"l","text":"$words"}"""

        assertEquals(LiveCardClock(false, now - 5000), chip(up, text("1:21:05")))
        assertEquals("1:16:44", chip(text("1:16:44"), text("1:21:05")))
        assertEquals("the table on the left, the countdown on the right", LiveCardClock(true, now + 5000), chip(text("A 14"), down))
        assertEquals(LiveCardClock(true, now + 5000), chip(down, text("12 of 60")))
        assertEquals("58:12", chip(text("58:12"), text("7th of 60")))
        assertEquals(LiveCardClock(true, now + 5000), chip(down, text("Not ready")))
        assertEquals(LiveCardClock(false, now - 5000), chip(up, text("1:30:00")))
        assertEquals("49:37", chip(text("49:37"), text("3rd of 150")))
    }

    @Test
    fun aCountdownEndsAtZeroAndStandsStill() {
        val card = card(left = """{"clock":{"mode":"down","atMs":10000}}""", gone = 60_000)
        val before = LiveCardFace.of(card, 4_000)!!
        assertEquals("the system takes the card at zero, then it is drawn again", 6_000L, before.goneInMs)
        val after = LiveCardFace.of(card, 10_000)!!
        assertNull(after.clock)
        assertEquals("0:00", after.still)
        assertEquals(50_000L, after.goneInMs)
    }

    @Test
    fun aCardPastItsEndIsNotDrawn() {
        val card = card(gone = 60_000)
        assertEquals(1L, LiveCardFace.of(card, 59_999)!!.goneInMs)
        assertNull(LiveCardFace.of(card, 60_000))
        assertNull(LiveCardFace.of(card, 99_000))
    }

    @Test
    fun theBarMovesInStepsWhileTheClockRuns() {
        val hour = 3_600_000L
        val up = """{"clock":{"mode":"up","atMs":0}}"""
        val running = card(left = up, progress = """{"fromMs":0,"toMs":${2 * hour}}""")
        assertEquals(50, LiveCardFace.of(running, hour)!!.percent)
        assertEquals("two hours in fifty steps", 144_000L, LiveCardFace.of(running, hour)!!.redrawInMs)
        assertEquals(100, LiveCardFace.of(running, 3 * hour)!!.percent)
        assertNull("full: nothing left to move", LiveCardFace.of(running, 3 * hour)!!.redrawInMs)

        val short = card(left = up, progress = """{"fromMs":0,"toMs":600000}""")
        assertEquals("never more often than once a minute", 60_000L, LiveCardFace.of(short, 0)!!.redrawInMs)

        val stopped = card(left = """{"text":"1:16:44"}""", progress = """{"fromMs":0,"toMs":600000}""")
        assertNull(LiveCardFace.of(stopped, 1000)!!.percent)
        assertNull(LiveCardFace.of(stopped, 1000)!!.redrawInMs)
    }

    @Test
    fun aBarWithoutALengthIsNone() {
        assertNull(card(progress = """{"fromMs":5,"toMs":5}""").progress)
    }

    @Test
    fun aPushCarriesACardOrAnEnd() {
        val card = """{"v":1,"id":"a","kind":"round","rev":7,"title":"T"}"""
        assertEquals(LiveCardPush.Show(LiveCard.parse(card)!!, start = true), LiveCardPush.parse("""{"event":"start","card":$card}"""))
        assertEquals(LiveCardPush.Show(LiveCard.parse(card)!!, start = false), LiveCardPush.parse("""{"event":"update","card":$card}"""))
        assertEquals(LiveCardPush.End("a", 8), LiveCardPush.parse("""{"event":"end","id":"a","rev":8}"""))
        assertEquals(LiveCardPush.End("a", null), LiveCardPush.parse("""{"event":"end","id":"a"}"""))
        assertEquals("with the whole card, as Apple's", LiveCardPush.End("a", 7), LiveCardPush.parse("""{"event":"end","card":$card}"""))
        assertNull(LiveCardPush.parse("""{"event":"end"}"""))
        assertNull(LiveCardPush.parse("""{"event":"dance","card":$card}"""))
        assertNull(LiveCardPush.parse("""{"event":"update"}"""))
        assertNull(LiveCardPush.parse("nonsense"))
    }

    @Test
    fun theCardsPathIsCheckedLikeAPushs() {
        val alias = PushNotifications.OPEN_ALIAS
        assertEquals("/en/stopwatch/1", PushNotifications.openablePath(alias, "/en/stopwatch/1"))
        assertNull(PushNotifications.openablePath(alias, "https://example.com/"))
        assertNull(PushNotifications.openablePath(alias, "/en/%2e%2e/logout"))
        assertNull(PushNotifications.openablePath("com.myspeedpuzzling.app.MainActivity", "/en/stopwatch/1"))
    }

    @Test
    fun noOtherAppReachesTheCards() {
        val android = "http://schemas.android.com/apk/res/android"
        val manifest = DocumentBuilderFactory.newInstance().apply { isNamespaceAware = true }.newDocumentBuilder().parse(File("src/main/AndroidManifest.xml"))
        fun attribute(tag: String, name: String, attribute: String): String {
            val nodes = manifest.getElementsByTagName(tag)
            return (0 until nodes.length).map { nodes.item(it) as org.w3c.dom.Element }
                .single { it.getAttributeNS(android, "name") == name }.getAttributeNS(android, attribute)
        }
        assertEquals("false", attribute("activity-alias", ".PushOpen", "exported"))
        assertEquals("false", attribute("receiver", ".live.LiveCardReceiver", "exported"))
        assertEquals("android.permission.BIND_QUICK_SETTINGS_TILE", attribute("service", ".live.StopwatchTileService", "permission"))
    }

    @Test
    fun theTilesNameFitsInEveryLanguage() {
        listOf("", "-cs", "-de", "-es", "-fr", "-ja").forEach { language ->
            val texts = File("src/main/res/values$language/live_strings.xml").readText()
            val label = texts.substringAfter("name=\"live_tile_stopwatch\">").substringBefore("<")
            assertTrue("$language: $label", label.length in 1..18)
        }
    }

    private fun card(left: String? = null, right: String? = null, progress: String? = null, gone: Long? = null): LiveCard = LiveCard.of(
        JSONObject().put("v", 1).put("id", "a").put("kind", "round").put("rev", 1).put("title", "T")
            .put("left", left?.let(::JSONObject)).put("right", right?.let(::JSONObject))
            .put("progress", progress?.let(::JSONObject)).put("goneAtMs", gone)
    )!!
}
