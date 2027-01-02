package com.myspeedpuzzling.app.live

import android.app.PendingIntent
import android.content.ContextWrapper
import androidx.core.app.NotificationCompat
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * What the notification of a card is told to be (LiveCardNotifications.dress). Without a device Android's own classes do
 * nothing, so this reads the calls to androidx's builder; how the phone draws them is for a phone to show.
 */
class LiveCardNotificationsTest {
    @Test
    fun aRunningStopwatchCountsUpInTheChip() {
        val drawn = draw("stopwatch", left = """{"clock":{"mode":"up","atMs":${NOW - 5000}}}""")
        assertEquals("live-stopwatch", drawn.channel)
        assertEquals(NOW - 5000, drawn.whenMs)
        assertEquals(true, drawn.showWhen)
        assertEquals(true, drawn.chronometer)
        assertEquals(false, drawn.down)
        assertEquals(true, drawn.promoted)
        assertEquals(true, drawn.ongoing)
        assertNull(drawn.chip)
        assertNull("nothing ends it", drawn.timeout)
        assertTrue(drawn.look is NotificationCompat.BigTextStyle)
    }

    @Test
    fun aStoppedStopwatchKeepsTheChipWithItsTimeForTwoHours() {
        val drawn = draw("stopwatch", left = """{"text":"1:16:44"}""", gone = NOW + 7_200_000)
        assertNull(drawn.chronometer)
        assertEquals(false, drawn.showWhen)
        assertEquals("1:16:44", drawn.chip)
        assertEquals("1:16:44", drawn.sub)
        assertEquals(true, drawn.promoted)
        assertEquals(true, drawn.ongoing)
        assertEquals(7_200_000L, drawn.timeout)
    }

    @Test
    fun aRunningRoundCountsDownWithABarUntilZero() {
        val drawn = draw(
            "round", left = """{"clock":{"mode":"down","atMs":${NOW + 60_000}}}""",
            progress = """{"fromMs":${NOW - 60_000},"toMs":${NOW + 60_000}}""", gone = NOW + 600_000
        )
        assertEquals("live-round", drawn.channel)
        assertEquals(NOW + 60_000, drawn.whenMs)
        assertEquals(true, drawn.down)
        assertEquals(true, drawn.promoted)
        assertEquals("drawn again at zero", 60_000L, drawn.timeout)
        assertEquals(50, (drawn.look as NotificationCompat.ProgressStyle).progress)
    }

    @Test
    fun aRoundAboutToStartHasItsClockOnTheRightAndKeepsTheChip() {
        val drawn = draw("round", left = """{"label":"Table","text":"A 14"}""", right = """{"clock":{"mode":"down","atMs":${NOW + 60_000}}}""")
        assertEquals(true, drawn.promoted)
        assertEquals(true, drawn.ongoing)
        assertEquals(true, drawn.chronometer)
        assertEquals(true, drawn.down)
    }

    @Test
    fun aRoundAtZeroIsNotOverYet() {
        val drawn = draw("round", left = """{"clock":{"mode":"down","atMs":${NOW - 1}}}""")
        assertEquals("0:00", drawn.chip)
        assertEquals(true, drawn.promoted)
    }

    @Test
    fun aRoundThatIsOverIsAnOrdinaryNotification() {
        val drawn = draw("round", left = """{"text":"58:12"}""", right = """{"text":"7th of 60"}""", gone = NOW + 3_600_000)
        assertEquals(false, drawn.promoted)
        assertEquals("can be swiped away", false, drawn.ongoing)
        assertNull(drawn.chip)
        assertEquals("58:12", drawn.sub)
        assertEquals(3_600_000L, drawn.timeout)
        assertEquals("live-round", drawn.channel)
        assertTrue(drawn.look is NotificationCompat.BigTextStyle)
    }

    @Test
    fun aButtonOnlyWhenTheCardHasOne() {
        assertEquals(listOf("Continue"), draw("stopwatch", left = """{"text":"1:00"}""", button = "\"Continue\"").buttons)
        assertEquals(emptyList<String>(), draw("stopwatch", left = """{"text":"1:00"}""").buttons)
    }

    private fun draw(
        kind: String, left: String, right: String = "null", progress: String = "null", button: String = "null", gone: Long? = null
    ): Calls {
        val card = LiveCard.parse(
            """{"v":1,"id":"a","kind":"$kind","rev":1,"title":"T","left":$left,"right":$right,"progress":$progress,"button":$button,"goneAtMs":$gone}"""
        )!!
        return Calls(card.kind.channel).also { LiveCardNotifications.dress(it, card, LiveCardFace.of(card, NOW)!!, color = 1, button = null) }
    }

    /** null = never told */
    private class Calls(val channel: String) : NotificationCompat.Builder(ContextWrapper(null), channel) {
        var whenMs: Long? = null
        var showWhen: Boolean? = null
        var chronometer: Boolean? = null
        var down: Boolean? = null
        var ongoing: Boolean? = null
        var promoted: Boolean? = null
        var chip: String? = null
        var sub: CharSequence? = null
        var timeout: Long? = null
        var look: NotificationCompat.Style? = null
        val buttons = mutableListOf<String>()

        override fun setWhen(`when`: Long) = apply { whenMs = `when` }
        override fun setShowWhen(show: Boolean) = apply { showWhen = show }
        override fun setUsesChronometer(b: Boolean) = apply { chronometer = b }
        override fun setChronometerCountDown(countsDown: Boolean) = apply { down = countsDown }
        override fun setOngoing(ongoing: Boolean) = apply { this.ongoing = ongoing }
        override fun setRequestPromotedOngoing(requestPromotedOngoing: Boolean) = apply { promoted = requestPromotedOngoing }
        override fun setShortCriticalText(shortCriticalText: String?) = apply { chip = shortCriticalText }
        override fun setSubText(text: CharSequence?) = apply { sub = text }
        override fun setTimeoutAfter(durationMs: Long) = apply { timeout = durationMs }
        override fun setStyle(style: NotificationCompat.Style?) = apply { look = style }
        override fun addAction(icon: Int, title: CharSequence?, intent: PendingIntent?) = apply { buttons += title.toString() }
    }

    private companion object {
        const val NOW = 1_798_700_000_000L
    }
}
