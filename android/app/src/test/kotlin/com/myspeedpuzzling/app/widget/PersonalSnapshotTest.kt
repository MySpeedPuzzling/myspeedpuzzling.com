package com.myspeedpuzzling.app.widget

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.util.Locale

class PersonalSnapshotTest {
    // The shape src/Services/Native/NativeWidgetPersonal.php sends (NativeWidgetPersonalTest pins the server side)
    private val payload = """
        {"version":1,"generatedAt":"2026-12-12T09:31:05+00:00","refreshAfterSeconds":1800,
         "player":{"name":"Puzzle Fan","country":"cz"},
         "month":{"month":"2026-12","solved":14},
         "progress":{"level":12,"xp":5400,"xpToNextLevel":340,"levelProgress":0.62},
         "rating":{"pieces":500,"rating":1534,"rank":87,"total":2140},
         "following":[
           {"players":["Anna"],"groupSize":1,"country":"de","puzzle":"Alpine Lake","brand":"Ravensburger","pieces":500,"seconds":2710,"piecesPlaced":null,"firstTry":true,"at":"2026-12-12T08:11:26+00:00"},
           {"players":["Ben","Cleo"],"groupSize":4,"country":null,"puzzle":"Cat Café","brand":null,"pieces":1000,"seconds":null,"piecesPlaced":640,"firstTry":false,"at":"2026-12-11T20:00:00+00:00"},
           {"players":[],"groupSize":2,"country":null,"puzzle":"Nobody shown","brand":null,"pieces":500,"seconds":100,"at":"2026-12-11T20:00:00+00:00"}
         ],
         "addedLater":{"x":1}}
    """.trimIndent()

    @Test
    fun parsesVersionOneAndIgnoresUnknownFields() {
        val snapshot = PersonalSnapshot.parse(payload)
        assertNotNull(snapshot)
        snapshot!!
        assertEquals(1800L, snapshot.refreshAfterSeconds)
        assertEquals("Puzzle Fan", snapshot.playerName)
        assertEquals(PersonalSnapshot.Month("2026-12", 14), snapshot.month)
        assertEquals(12, snapshot.progress?.level)
        assertEquals(340L, snapshot.progress?.xpToNextLevel)
        assertEquals(0.62f, snapshot.progress!!.levelProgress, 0.0001f)
        assertEquals(PersonalSnapshot.Rating(500, 1534, 87, 2140), snapshot.rating)
        // A row naming nobody is dropped - the server sends none, the widget never draws an empty name either
        assertEquals(2, snapshot.following.size)
        assertEquals(2710, snapshot.following[0].seconds)
        assertTrue(snapshot.following[0].firstTry)
        assertNull(snapshot.following[1].seconds)
        assertEquals(640, snapshot.following[1].piecesPlaced)
        assertEquals("2026-12-12T08:11:26Z", snapshot.following[0].at.toString())
    }

    @Test
    fun optedOutPartsAreNull() {
        val snapshot = PersonalSnapshot.parse("""{"version":1,"month":{"month":"2026-12","solved":0},"progress":null,"rating":null,"following":[]}""")
        assertNotNull(snapshot)
        assertNull(snapshot!!.progress)
        assertNull(snapshot.rating)
        assertNull(snapshot.refreshAfterSeconds)
        assertEquals(0, snapshot.following.size)
    }

    @Test
    fun topLevelHasNoNextLevelAndProgressStaysInRange() {
        val snapshot = PersonalSnapshot.parse("""{"version":1,"month":{"solved":3},"progress":{"level":50,"xp":999999,"xpToNextLevel":null,"levelProgress":1.7}}""")
        assertNull(snapshot!!.progress!!.xpToNextLevel)
        assertEquals(1f, snapshot.progress?.levelProgress ?: 0f, 0f)
        assertNull(snapshot.month.month)
    }

    @Test
    fun anythingElseIsNoSnapshot() {
        assertNull(PersonalSnapshot.parse("<html>challenge</html>"))
        assertNull(PersonalSnapshot.parse("""{"version":2,"month":{"solved":1}}"""))
        assertNull(PersonalSnapshot.parse("""{"error":"invalid_token"}"""))
    }

    @Test
    fun namesOfAPairOrTeamCountTheOnesNotShown() {
        fun followed(players: List<String>, size: Int) = PersonalSnapshot.Followed(players, size, null, "P", null, 500, 1, null, false, null)
        assertEquals("Anna", followed(listOf("Anna"), 1).names())
        assertEquals("Anna & Ben", followed(listOf("Anna", "Ben"), 2).names())
        assertEquals("Anna & Ben +2", followed(listOf("Anna", "Ben", "Cleo"), 4).names())
        assertEquals("Anna +1", followed(listOf("Anna"), 2).names())
    }

    @Test
    fun monthNameIsTheStandAloneFormInThePhonesLanguage() {
        assertEquals("December", WidgetFormat.monthName("2026-12", Locale.ENGLISH))
        assertEquals("Prosinec", WidgetFormat.monthName("2026-12", Locale.forLanguageTag("cs")))
        assertNull(WidgetFormat.monthName("garbage", Locale.ENGLISH))
    }
}
