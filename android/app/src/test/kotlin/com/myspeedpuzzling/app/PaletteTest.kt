package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** The app's own colours live in res/values/palette.xml only, so that a second look needs one list (dark-mode.md). */
class PaletteTest {
    /** Today's values, written out a second time on purpose: moving them into one file must not change a shade */
    @Test
    fun theLightColoursAreTheOnesThePlayersKnow() {
        assertEquals(
            mapOf(
                "mspPage" to "FFFFFF", "mspMenuGround" to "F3F5F9", "mspDimming" to "2B3445", "mspInk" to "2B3445", "mspQuiet" to "7D879C", "mspLine" to "E3E9EF",
                "mspCoral" to "FE696A", "mspOnCoral" to "FFFFFF", "mspCoralWords" to "C7393B", "mspBarTint" to "FE696A", "mspBarIcon" to "4B566B",
                "mspBarLift" to "F3F5F9", "mspBadge" to "FE696A", "mspTabIdle" to "4B566B", "mspTabSelected" to "E5484D",
                "mspTabSelectedName" to "2B3445", "mspTabTile" to "FFE1E1", "mspTabRipple" to "1F2B3445",
                "mspSearchField" to "F0F2F5", "mspSearchHint" to "7D879C",
            ),
            light(),
        )
    }

    @Test
    fun theDarkColoursAreTheDesigns() {
        assertEquals(
            mapOf(
                "mspPage" to "0F1526", "mspMenuGround" to "0B1020", "mspDimming" to "000000", "mspInk" to "EEF1F8", "mspQuiet" to "8F9AB3", "mspLine" to "2D3650",
                "mspCoral" to "FE696A", "mspOnCoral" to "FFFFFF", "mspCoralWords" to "FF8A8B", "mspBarTint" to "FF8A8B", "mspBarIcon" to "CDD4E3",
                "mspBarLift" to "1C243A", "mspBadge" to "FE696A", "mspTabIdle" to "CDD4E3", "mspTabSelected" to "EE5253",
                "mspTabSelectedName" to "EEF1F8", "mspTabTile" to "472A3B", "mspTabRipple" to "1FEEF1F8", "mspSearchField" to "29324C",
                "mspSearchHint" to "ABB5CA",
            ),
            dark(),
        )
    }

    /** A name without a dark value would keep its light one on a dark page */
    @Test
    fun everyNameHasALightAndADarkValue() {
        val names = Regex("""<attr name="(msp\w+)"""").findAll(palette()).map { it.groupValues[1] }.toSet()
        assertEquals(names, light().keys)
        assertEquals(names, dark().keys)
    }

    /** EmptyPage knows the dark ground by its number */
    @Test
    fun theEmptyPageCheckKnowsTheDarkGround() =
        assertEquals(dark().getValue("mspPage"), "%06X".format(EmptyPage.DARK_GROUND and 0xFFFFFF))

    /** The app can turn dark, and says so to the site; whether a page does is the site's switch (LookTest: silent = light) */
    @Test
    fun theDarkLookIsInThisBuild() = org.junit.Assert.assertTrue(BuildConfig.DARK_LOOK)

    /** Android draws a page's date, time and choice list and our long-press menu with its own names: one left light is
     *  black words on dark blue (seen 2026-12-28), one ground left light is a white window */
    @Test
    fun theDarkLookAlsoTurnsTheNamesAndroidsOwnWindowsTake() {
        val themes = File("src/main/res/values/themes.xml").readText()
        fun items(style: String) = Regex("""<style name="${Regex.escape(style)}".*?</style>""", RegexOption.DOT_MATCHES_ALL).find(themes)!!.value
            .let { Regex("""<item name="([\w:]+)"""").findAll(it).map { item -> item.groupValues[1] }.toSet() }
        val words = setOf("android:colorBackgroundFloating", "android:textColorPrimary", "android:textColorSecondary", "android:textColorAlertDialogListItem")
        assertEquals(emptySet<String>(), words + "android:textColorHint" + "android:alertDialogTheme" - items("MspDarkLook"))
        assertEquals(emptySet<String>(), words - items("MspDarkLook.AndroidDialog"))
        assertTrue("words on coral stay white", items("MspDarkLook").none { it.endsWith("Inverse") })
    }

    /** Black is a mask the code tints; the launcher's shortcuts and the widgets have their own colours */
    @Test
    fun noPictureOrLayoutOfTheAppTypesItsOwnColour() {
        val typed = listOf("drawable", "color", "layout")
            .flatMap { File("src/main/res/$it").listFiles().orEmpty().toList() }
            .filter { it.extension == "xml" && !it.name.contains("widget") && !it.name.startsWith("ic_shortcut_") && it.name !in SYSTEM_DRAWN }
            .flatMap { file -> Regex("#[0-9A-Fa-f]{6,8}\\b").findAll(file.readText().replace(Regex("<!--.*?-->", RegexOption.DOT_MATCHES_ALL), "")).map { file.name to it.value } }
            .filter { (_, colour) -> colour != "#00000000" && colour != "#FF000000" }
        assertEquals(emptyList<Pair<String, String>>(), typed)
    }

    /** A -night value follows the phone, not the app: it would paint dark bars around a light page */
    @Test
    fun onlyTheWidgetsHaveNightResources() {
        val night = File("src/main/res").listFiles().orEmpty().filter { it.name.contains("-night") }.flatMap { it.listFiles().orEmpty().toList() }
        assertTrue(night.isNotEmpty())
        assertEquals(emptyList<String>(), night.map { it.name }.filterNot { it.startsWith("widget_") })
    }

    companion object {
        /** Drawn by the system outside the app's theme: the status bar's small icon and the launch picture */
        private val SYSTEM_DRAWN = setOf("ic_notification.xml", "splash_logo.xml")

        private fun palette() = File("src/main/res/values/palette.xml").readText()

        /** Name to value, without the # */
        fun light(): Map<String, String> = values("MspPalette")

        fun dark(): Map<String, String> = values("MspPaletteDark")

        private fun values(style: String): Map<String, String> = Regex("""<item name="(msp\w+)">#([0-9A-Fa-f]{6,8})</item>""")
            .findAll(palette().substringAfter("<style name=\"$style\"").substringBefore("</style>"))
            .associate { it.groupValues[1] to it.groupValues[2] }
    }
}
