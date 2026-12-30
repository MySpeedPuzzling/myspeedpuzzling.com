package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The lines the page sends (ActionListComponent.kt; iOS ActionListTests) */
class ActionListTest {
    @Test
    fun theComponentKeepsItsContractName() {
        assertEquals("action-list", ActionListComponent.NAME)
    }

    @Test
    fun theLinesAreRead() {
        val list = ActionList.of(
            """{"title":"Camp Sight","note":"500 pieces","picture":null,"lines":[
                {"label":"Add","note":null,"end":null,"members":null,"icon":null,"group":0,"heading":null,"chosen":false,"danger":false,"off":false},
                {"label":"Lend","note":"To a friend","end":"New","members":"Members only","icon":"data:image/png;base64,AA==","group":1,"heading":"Moderation","chosen":true,"danger":true,"off":true}
            ]}"""
        )!!

        assertEquals("Camp Sight", list.title)
        assertEquals("500 pieces", list.note)
        assertNull(list.picture)
        assertEquals(ActionList.Line("Add", null, null, null, null, 0, null, chosen = false, danger = false, off = false), list.lines[0])
        assertEquals(
            ActionList.Line("Lend", "To a friend", "New", "Members only", "data:image/png;base64,AA==", 1, "Moderation", chosen = true, danger = true, off = true),
            list.lines[1]
        )
    }

    @Test
    fun aMessageThisVersionCannotReadShowsNothing() {
        assertNull(ActionList.of("not json"))
        assertNull(ActionList.of("""{"title":"Camp Sight"}"""))
        assertNull(ActionList.of("""{"title":"Camp Sight","lines":[]}"""))
        assertNull(ActionList.of("""{"title":"Camp Sight","lines":[{"note":"no words"}]}"""))
        assertTrue(ActionList.of("""{"lines":[{"label":"Add"}]}""")!!.lines.single().heading == null)
    }
}
