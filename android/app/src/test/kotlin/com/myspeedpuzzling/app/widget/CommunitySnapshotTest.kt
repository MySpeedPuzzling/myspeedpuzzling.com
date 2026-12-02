package com.myspeedpuzzling.app.widget

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Test

class CommunitySnapshotTest {
    private val payload = """
        {"version":1,"generatedAt":"2026-12-02T09:31:05+00:00","refreshAfterSeconds":1800,
         "last24h":{"solved":812,"puzzlers":344,"pieces":512340},
         "fastest":{"seconds":1700,"pieces":500,"puzzle":"Sunset Harbour","brand":"Ravensburger","player":"Puzzle Fan","country":"cz","at":"2026-12-02T09:25:26+00:00"},
         "latest":[{"seconds":null,"pieces":1000,"puzzle":"Cat Café","brand":null,"player":"#ABC","country":null,"at":"2026-12-02T08:11:26+00:00"}],
         "mostSolved":{"puzzle":"Alpine Lake","brand":null,"pieces":500,"solves":14},
         "allTime":{"solved":523496,"puzzlers":11320,"pieces":263226251,"hours":609464},
         "somethingAddedLater":{"x":1}}
    """.trimIndent()

    @Test
    fun parsesVersionOneAndIgnoresUnknownFields() {
        val snapshot = CommunitySnapshot.parse(payload)
        assertNotNull(snapshot)
        snapshot!!
        assertEquals(812, snapshot.solved)
        assertEquals(344, snapshot.puzzlers)
        assertEquals(512340L, snapshot.pieces)
        assertEquals(1800L, snapshot.refreshAfterSeconds)
        assertEquals(1700, snapshot.fastest?.seconds)
        assertEquals("Puzzle Fan", snapshot.fastest?.player)
        assertEquals(1, snapshot.latest.size)
        assertNull(snapshot.latest[0].seconds)
        assertNull(snapshot.latest[0].brand)
        assertNull(snapshot.latest[0].country)
        assertEquals(523496L, snapshot.allTimeSolved)
        assertEquals(CommunitySnapshot.MostSolved("Alpine Lake", null, 500, 14), snapshot.mostSolved)
    }

    @Test
    fun aQuietDayHasNoFastest() {
        val snapshot = CommunitySnapshot.parse("""{"version":1,"generatedAt":"2026-12-02T09:31:05+00:00","last24h":{"solved":0,"puzzlers":0,"pieces":0},"fastest":null,"latest":[]}""")
        assertNotNull(snapshot)
        assertNull(snapshot!!.fastest)
        assertEquals(0, snapshot.latest.size)
        assertNull(snapshot.allTimeSolved)
        assertNull(snapshot.mostSolved)
    }

    @Test
    fun anythingElseIsNoSnapshot() {
        assertNull(CommunitySnapshot.parse("<html>challenge</html>"))
        assertNull(CommunitySnapshot.parse("""{"version":2,"last24h":{"solved":1,"puzzlers":1,"pieces":1}}"""))
    }

    @Test
    fun formats() {
        assertEquals("28:20", WidgetFormat.duration(1700))
        assertEquals("1:02:03", WidgetFormat.duration(3723))
        assertEquals("🇨🇿 ", WidgetFormat.flag("cz"))
        assertEquals("", WidgetFormat.flag("gb-sct"))
        assertEquals("", WidgetFormat.flag(null))
    }
}
