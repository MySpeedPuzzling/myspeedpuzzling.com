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
            assertTrue(tab, File(res, "drawable/ic_tab_${tab}_outline.xml").readText().contains("#4B566B"))
            assertTrue(tab, File(res, "drawable/ic_tab_${tab}_fill.xml").readText().contains("#E5484D"))
        }
    }

    @Test
    fun addIsTheCoralDiscInBothStates() {
        val add = File(res, "drawable/ic_tab_add.xml").readText()
        assertTrue(add.startsWith("<?xml") && add.contains("<vector"))
        assertTrue(add.contains("#FE696A"))
    }

    @Test
    fun colorsMeetWcag() {
        val colors = Regex("""<color name="(\w+)">#([0-9A-Fa-f]{6})</color>""")
            .findAll(File(res, "values/tab_bar.xml").readText())
            .associate { it.groupValues[1] to it.groupValues[2] }
        val white = "FFFFFF"
        // Labels (text): 4.5:1
        assertTrue(contrast(colors.getValue("msp_tab_idle"), white) >= 4.5)
        assertTrue(contrast(colors.getValue("msp_tab_label_selected"), colors.getValue("msp_tab_tile")) >= 4.5)
        // Icons (graphics, WCAG 1.4.11): 3:1
        assertTrue(contrast(colors.getValue("msp_tab_selected"), colors.getValue("msp_tab_tile")) >= 3.0)
    }

    @Test
    fun theRingSitsOutsideThePictureWithinTheIcon() {
        val geometry = TabBarStyle.ringGeometry(36f, 24f, 1.5f, 1.5f)
        assertEquals(6f, geometry.avatarInset, 0.001f)
        assertEquals(14.25f, geometry.ringRadius, 0.001f)
        // The ring's outer edge stays inside the 36 dp icon
        assertTrue(geometry.ringRadius + 0.75f <= 18f)
    }

    @Test
    fun theTileFitsANarrowItemAndStays71dpOnAWideOne() {
        val density = 3f
        // 411 dp phone: an 82 dp item keeps the 71 x 64 dp tile
        assertEquals(Pair(71f * density, 64f * density), TabTileDrawable.tileSize(82f * density, 80f * density, density))
        // 360 dp: a 72 dp item - 71 dp, half a dp of air each side
        assertEquals(71f * density, TabTileDrawable.tileSize(72f * density, 80f * density, density).first, 0.01f)
        // 320 dp: a 64 dp item - the tile shrinks to 63 dp instead of being clipped
        assertEquals(63f * density, TabTileDrawable.tileSize(64f * density, 80f * density, density).first, 0.01f)
    }

    @Test
    fun theSelectedLabelMeetsAAOnTheTile() {
        val colors = Regex("""<color name="(\w+)">#([0-9A-Fa-f]{6})</color>""")
            .findAll(File(res, "values/tab_bar.xml").readText())
            .associate { it.groupValues[1] to it.groupValues[2] }
        // Jan 2026-12-03: confirm the dark label on the tile (10.2:1)
        assertTrue(contrast(colors.getValue("msp_tab_label_selected"), colors.getValue("msp_tab_tile")) >= 10.0)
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
