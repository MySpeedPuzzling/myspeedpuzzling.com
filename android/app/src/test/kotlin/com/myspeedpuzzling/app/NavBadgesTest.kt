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
    fun theBadgeKeepsItsMarginFromTheToolbarsEnds() {
        // Illustrative numbers in the shape of the emulator case (1080 px wide bar, Display size "Large" = 3.5x, so 4 dp = 14 px)
        assertEquals("past the right edge: in by the overflow + the margin", 1092 - (1080 - 14), NavButtons.badgeInwardShift(973, 1092, 1080, 14))
        assertEquals("flush with the edge (Material's own last resort): still 14 px in", 14, NavButtons.badgeInwardShift(961, 1080, 1080, 14))
        assertEquals("already inside: untouched", 0, NavButtons.badgeInwardShift(950, 1060, 1080, 14))
        assertEquals("exactly at the margin: untouched", 0, NavButtons.badgeInwardShift(950, 1066, 1080, 14))
        assertEquals("RTL - the last action on the left: in by the overflow there", 14 + 9, NavButtons.badgeInwardShift(-9, 110, 1080, 14))
        assertEquals("a one-digit badge on a normal phone: untouched", 0, NavButtons.badgeInwardShift(1000, 1043, 1080, 11))
    }

    @Test
    fun theBadgeContrastIsDocumented() {
        // White on brand coral #FE696A (Jan's pick 2026-12-03): 2.8:1 - native-chrome.md "Top bar"; the number is bold
        fun channel(c: Int): Double = (c / 255.0).let { if (it <= 0.03928) it / 12.92 else Math.pow((it + 0.055) / 1.055, 2.4) }
        val coral = 0.2126 * channel(0xFE) + 0.7152 * channel(0x69) + 0.0722 * channel(0x6A)
        assertEquals(2.8, 1.05 / (coral + 0.05), 0.05)
    }
}
