package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The top bar's unread badges (NavBadges.kt, docs/features/mobile-apps/native-chrome.md "Top bar") */
class NavBadgesTest {
    @Test
    fun theBadgeText() {
        assertNull("zero = no badge", NavButtons.badgeText(0))
        assertNull(NavButtons.badgeText(-1))
        assertEquals("1", NavButtons.badgeText(1))
        assertEquals("9", NavButtons.badgeText(9))
        assertEquals("9+", NavButtons.badgeText(10))
        assertEquals("9+", NavButtons.badgeText(100))
    }

    @Test
    fun theSpokenLabel() {
        assertEquals("Messages, unread: 2", NavButtons.badgeLabel("Messages", "Messages, unread: %count%", 2))
        assertEquals("Messages, unread: 9+", NavButtons.badgeLabel("Messages", "Messages, unread: %count%", 12))
        assertEquals("no badge: the title", "Messages", NavButtons.badgeLabel("Messages", "Messages, unread: %count%", 0))
        assertEquals("Messages", NavButtons.badgeLabel("Messages", null, 2))
    }

    @Test
    fun theLiveUpdateMessage() {
        val json = org.json.JSONObject("""{"badges":[{"id":"messages","badge":3},{"id":"notifications","badge":0},{"id":"x","badge":null},{"badge":1}]}""")
        assertEquals(mapOf("messages" to 3, "notifications" to 0), NavButtons.badgesOf(json))
        assertEquals(emptyMap<String, Int>(), NavButtons.badgesOf(org.json.JSONObject("{}")))
    }

    @Test
    fun onlyChangedCountsRedraw() {
        val known = mapOf("messages" to 2, "notifications" to 0)
        assertFalse(NavButtons.countsChange(known, mapOf("messages" to 2)))
        assertTrue(NavButtons.countsChange(known, mapOf("messages" to 0)))
        assertTrue(NavButtons.countsChange(known, mapOf("other" to 0)))
    }

    @Test
    fun theToolbarOffsetMovesTheBadgeOntoTheIcon() {
        // Material's toolbar helper adds 12 dp each way (BadgeUtils.setToolbarOffset); ToolbarBadge adds the same to the
        // badge's own offsets - at 2.625x (Pixel 8) 12 dp = 31 px on top of M3's 12 dp text offset
        assertEquals(31 + 31, NavButtons.toolbarBadgeOffset(31, 31))
        assertEquals("no extra = Material's own", 31, NavButtons.toolbarBadgeOffset(31, 0))
        assertEquals("never outwards", 31, NavButtons.toolbarBadgeOffset(31, -10))
    }

    @Test
    fun theBadgeContrastIsDocumented() {
        // White on brand coral #FE696A (Jan's pick 2026-12-03): 2.8:1 - native-chrome.md "Top bar"; the number is bold
        fun channel(c: Int): Double = (c / 255.0).let { if (it <= 0.03928) it / 12.92 else Math.pow((it + 0.055) / 1.055, 2.4) }
        val coral = 0.2126 * channel(0xFE) + 0.7152 * channel(0x69) + 0.0722 * channel(0x6A)
        assertEquals(2.8, 1.05 / (coral + 0.05), 0.05)
    }
}
