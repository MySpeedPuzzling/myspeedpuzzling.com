package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class PageNameTest {
    @Test
    fun `the bar names the page only while its heading is out of sight`() {
        assertEquals("Puzzle 1", PageName.parse("""{"name":" Puzzle 1 ","gone":true}"""))
        assertNull(PageName.parse("""{"name":"Puzzle 1","gone":false}"""))
        assertNull(PageName.parse("""{"name":"","gone":true}"""))
        assertNull(PageName.parse("""{"name":null,"gone":true}"""))
        assertNull(PageName.parse("not json"))
    }

    @Test
    fun `a page is the same one whatever its anchor`() {
        assertTrue(PageName.samePage("https://a.test/en/puzzle/1", "https://a.test/en/puzzle/1#comments"))
        assertFalse(PageName.samePage("https://a.test/en/puzzle/1", "https://a.test/en/puzzle/2"))
        assertFalse("nobody said which page it was", PageName.samePage(null, "https://a.test/en/puzzle/2"))
    }
}
