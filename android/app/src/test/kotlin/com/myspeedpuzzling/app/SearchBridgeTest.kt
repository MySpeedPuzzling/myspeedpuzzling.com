package com.myspeedpuzzling.app

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The native search screen's decisions (SearchComponent.kt, docs/features/site-search.md) */
class SearchBridgeTest {
    @Test
    fun theComponentKeepsItsContractName() {
        assertEquals("search", SearchComponent.NAME)
    }

    @Test
    fun textTypedBeforeThePageConnectedGoesToThePage() {
        assertEquals(SearchBridge.OnConnect.SendToPage("lighth"), SearchBridge.onConnect("lighth", ""))
        assertEquals(SearchBridge.OnConnect.SendToPage("lighth"), SearchBridge.onConnect("lighth", null))
    }

    @Test
    fun aPageStartedWithATextFillsAnEmptyField() {
        assertEquals(SearchBridge.OnConnect.ShowInField("Ravensburger"), SearchBridge.onConnect("", "Ravensburger"))
    }

    @Test
    fun nothingToDoWhenBothSayTheSame() {
        assertNull(SearchBridge.onConnect("", null))
        assertNull(SearchBridge.onConnect(" sarah ", "sarah"))
    }

    @Test
    fun aFillChangesTheFieldOnlyWhenItSaysSomethingElse() {
        assertEquals("Ravensburger", SearchBridge.fillText("rav", "Ravensburger"))
        assertEquals("4005556123456", SearchBridge.fillText("", "4005556123456"))
        assertNull(SearchBridge.fillText("sarah", " sarah"))
    }

    @Test
    fun theRepliesThePageReads() {
        JSONObject(SearchBridge.query("  abc  d ")).let {
            assertEquals("query", it.getString("action"))
            assertEquals("abc d", it.getString("query"))
        }
        assertEquals("submit", JSONObject(SearchBridge.submit("x")).getString("action"))
        JSONObject(SearchBridge.scan()).let {
            assertEquals("scan", it.getString("action"))
            assertFalse(it.has("query"))
        }
        assertEquals(SearchBridge.MAX_LENGTH, JSONObject(SearchBridge.query("a".repeat(150))).getString("query").length)
    }

    @Test
    fun theConnectDataThePageSends() {
        val data = SearchBridge.connectData("""{"placeholder":"Puzzles, players, events, EAN…","scanTitle":"Scan a barcode","scanLocked":true,"query":"","metadata":{"url":"https://myspeedpuzzling.com/native/en/search"}}""")
        assertTrue(data.scanLocked)
        assertEquals("Puzzles, players, events, EAN…", data.placeholder)
        assertEquals("", data.query)

        val broken = SearchBridge.connectData("not json")
        assertFalse(broken.scanLocked)
        assertNull(broken.placeholder)
    }

    @Test
    fun aFillCarriesItsText() {
        assertEquals("sarah", SearchBridge.fillQuery("""{"query":"sarah"}"""))
        assertNull(SearchBridge.fillQuery("{}"))
        assertNull(SearchBridge.fillQuery("nope"))
    }
}
