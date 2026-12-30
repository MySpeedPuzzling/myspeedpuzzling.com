package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import kotlin.math.pow

/** The tab bar of proposal C (docs/features/mobile-apps/native-chrome.md "Tab bar"): icons per state and contrast. */
class TabBarStyleTest {
    private val res = File("src/main/res")
    private val tabs = listOf("home", "puzzles", "community", "profile")

    @Test
    fun everyTabIconIsTheOutlineWhenIdleAndTheFillWhenSelected() {
        for (tab in tabs) {
            val selector = File(res, "drawable/ic_tab_$tab.xml").readText()
            val checked = Regex("""state_checked="true"\s+android:drawable="@drawable/(\w+)"""").find(selector)?.groupValues?.get(1)
            assertEquals(tab, "ic_tab_${tab}_fill", checked)
            assertTrue(tab, selector.contains("""<item android:drawable="@drawable/ic_tab_${tab}_outline" />"""))
            assertTrue(tab, File(res, "drawable/ic_tab_${tab}_outline.xml").readText().contains("\"?attr/mspTabIdle\""))
            assertTrue(tab, File(res, "drawable/ic_tab_${tab}_fill.xml").readText().contains("\"?attr/mspTabSelected\""))
        }
    }

    @Test
    fun addIsTheDiscInTheMainColourInBothStates() {
        val add = File(res, "drawable/ic_tab_add.xml").readText()
        assertTrue(add.startsWith("<?xml") && add.contains("<vector"))
        assertTrue(add.contains("\"?attr/mspCoral\""))
    }

    @Test
    fun colorsMeetWcag() {
        for (colors in listOf(PaletteTest.light(), PaletteTest.dark())) {
            // Labels (text): 4.5:1
            assertTrue(contrast(colors.getValue("mspTabIdle"), colors.getValue("mspPage")) >= 4.5)
            assertTrue(contrast(colors.getValue("mspTabSelectedName"), colors.getValue("mspTabTile")) >= 4.5)
            // Icons (graphics, WCAG 1.4.11): 3:1
            assertTrue(contrast(colors.getValue("mspTabSelected"), colors.getValue("mspTabTile")) >= 3.0)
        }
        // The Add disc on the dark bar; brand coral on white is below it (Jan's pick)
        assertTrue(contrast(PaletteTest.dark().getValue("mspCoral"), PaletteTest.dark().getValue("mspPage")) >= 3.0)
    }

    @Test
    fun theRingEndsOnTheSlotsBottomEdgeLikeTheGlyphs() {
        val g = TabBarStyle.ringGeometry(TabBarStyle.ICON_DP, TabBarStyle.AVATAR_DP, TabBarStyle.RING_GAP_DP, TabBarStyle.RING_WIDTH_DP)
        // Outer edge of the ring = the 28 dp slot's bottom edge, where every glyph and the disc end
        assertEquals(28f, g.centerY + g.ringRadius + 0.75f, 0.001f)
        assertEquals(3f, g.avatarLeft, 0.001f)
        assertEquals(13.25f, g.ringRadius, 0.001f)
        // and its top stays inside the slot
        assertTrue(g.centerY - g.ringRadius - 0.75f >= 0f)
    }

    @Test
    fun everyGlyphEndsOnTheSlotsBottomEdge() {
        // Visible bottom of each glyph in its 24 dp box: Phosphor's 256-unit box (build_tab_icons.py BOTTOM), Lucide's
        // puzzle reaches 22 of its 24 units plus half its 1.5-unit line (LUCIDE_BOTTOM)
        val bottoms = mapOf("home" to 224 * 24f / 256f, "puzzles" to 22.75f, "community" to 208 * 24f / 256f, "profile" to 232 * 24f / 256f)
        for ((tab, bottom) in bottoms) {
            for (state in listOf("outline", "fill")) {
                val xml = File(res, "drawable/ic_tab_${tab}_$state.xml").readText()
                val top = Regex("""translateY="([0-9.]+)"""").find(xml)!!.groupValues[1].toFloat()
                assertEquals("$tab $state", 28f, top + bottom, 0.01f)
            }
        }
        assertTrue(File(res, "drawable/ic_tab_add.xml").readText().contains("""android:width="28dp""""))
    }

    @Test
    fun theTileFitsANarrowItemAndStays71dpOnAWideOne() {
        val density = 3f
        // 411 dp phone: an 82 dp item of the 64 dp bar keeps the 71 x 52 dp tile
        assertEquals(Pair(71f * density, 52f * density), TabTileDrawable.tileSize(82f * density, 64f * density, density))
        // 360 dp: a 72 dp item - 71 dp, half a dp of air each side
        assertEquals(71f * density, TabTileDrawable.tileSize(72f * density, 64f * density, density).first, 0.01f)
        // 320 dp: a 64 dp item - the tile shrinks to 63 dp instead of being clipped
        assertEquals(63f * density, TabTileDrawable.tileSize(64f * density, 64f * density, density).first, 0.01f)
    }

    @Test
    fun theSelectedLabelMeetsAAOnTheTile() {
        val colors = PaletteTest.light()
        // Jan 2026-12-03: confirm the dark label on the tile (10.2:1)
        assertTrue(contrast(colors.getValue("mspTabSelectedName"), colors.getValue("mspTabTile")) >= 10.0)
    }

    private fun contrast(a: String, b: String): Double {
        val la = luminance(a)
        val lb = luminance(b)
        return (maxOf(la, lb) + 0.05) / (minOf(la, lb) + 0.05)
    }

    private fun luminance(hex: String): Double {
        val channels = (0 until 3).map { hex.substring(it * 2, it * 2 + 2).toInt(16) / 255.0 }
            .map { if (it <= 0.03928) it / 12.92 else ((it + 0.055) / 1.055).pow(2.4) }
        return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2]
    }
}
