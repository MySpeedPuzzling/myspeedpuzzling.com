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
                "mspPage" to "FFFFFF", "mspMenuGround" to "F3F5F9", "mspDimming" to "732B3445", "mspCardEdge" to "00000000", "mspInk" to "2B3445", "mspQuiet" to "7D879C", "mspLine" to "E3E9EF",
                "mspCoral" to "FE696A", "mspOnCoral" to "FFFFFF", "mspCoralWords" to "C7393B", "mspDanger" to "C7393B", "mspBarTint" to "FE696A", "mspBarIcon" to "4B566B",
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
                "mspPage" to "0F1526", "mspMenuGround" to "1C243A", "mspDimming" to "80000000", "mspCardEdge" to "4A5676", "mspInk" to "EEF1F8", "mspQuiet" to "8F9AB3", "mspLine" to "2D3650",
                "mspCoral" to "7457E0", "mspOnCoral" to "FFFFFF", "mspCoralWords" to "BCAEFF", "mspDanger" to "FF8A8B", "mspBarTint" to "BCAEFF", "mspBarIcon" to "CDD4E3",
                "mspBarLift" to "1C243A", "mspBadge" to "D23C40", "mspTabIdle" to "CDD4E3", "mspTabSelected" to "DDD5FF",
                "mspTabSelectedName" to "FFFFFF", "mspTabTile" to "43388A", "mspTabRipple" to "1FEEF1F8", "mspSearchField" to "29324C",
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

    /**
     * Android draws a page's date, time and choice list and our long-press menu with its own names: one left light is black
     * words on dark blue (seen 2026-12-28), one ground left light is a white window or, with the words turned, white on white
     * (the clock's face in 1.4.0). Every window of Android's a page can open is in this list, with the words and the ground
     * it takes: a new one is looked at in both looks and gets its line.
     */
    @Test
    fun everyWindowOfAndroidsIsReadableInTheDark() {
        val overlay = "android:alertDialogTheme"
        val windows = mapOf(
            "a date" to Window("android:datePickerDialogTheme", ground = "android:colorBackground"),
            "a time, its clock and its keyboard way" to Window("android:timePickerDialogTheme", ground = "android:colorBackground"),
            "the clock's face" to Window("android:timePickerStyle", ground = "android:numbersBackgroundColor"),
            "a date with time, a month, a week, a colour" to Window(overlay, ground = "android:colorBackgroundFloating"),
            "a choice list, one or several" to Window(overlay, ground = "android:colorBackgroundFloating", words = "android:textColorAlertDialogListItem"),
            "our long-press menu" to Window(null, ground = "android:colorBackgroundFloating"),
        )
        val look = items("MspDarkLook")
        for ((name, window) in windows) {
            val own = window.theme?.let { theme(look, it) } ?: look
            val ground = colour(own.getValue(window.ground), dark())
            for (words in setOf(window.words, "android:textColorSecondary")) {
                assertReadable("$name: $words", colour(own[words] ?: look.getValue(words), dark()), ground)
            }
        }
        assertEquals("the four windows stand on one ground", 1, windows.filterKeys { it != "the clock's face" }.values
            .map { (it.theme?.let { theme -> theme(look, theme) } ?: look).getValue(it.ground) }.toSet().size)
        assertTrue("words on coral stay white", look.keys.none { it.endsWith("Inverse") })
    }

    /**
     * The same windows in the light look. The words of the buttons ("Clear", "Cancel", "Set") take the darker coral: the brand
     * coral is 2.8:1 on white. It stays for the chosen dot, a date's and a time's head, circle and hand, and with the circle
     * for today's number: Android has one colour for both
     */
    @Test
    fun theButtonsOfAndroidsWindowsAreReadableInTheLight() = buttonsAreReadable("MspTheme", light())

    /** In the dark the main colour is a purple for white words on it: as a word it is 3:1 on a window */
    @Test
    fun theButtonsOfAndroidsWindowsAreReadableInTheDark() {
        buttonsAreReadable("MspDarkLook", dark())
        assertReadable("white on a chosen day", dark().getValue("mspOnCoral"), dark().getValue("mspCoral"))
        val errorScreen = File("src/main/res/layout/msp_error.xml").readText()
        for (button in errorScreen.split("<com.google.android.material.button.MaterialButton").drop(1).filter { it.contains("Button.TextButton") }) {
            assertTrue("a button of the error screen without a ground", button.contains("android:textColor=\"?attr/mspBarTint\""))
        }
        assertReadable("the error screen's words", dark().getValue("mspBarTint"), dark().getValue("mspPage"))
    }

    /** "Delete" is red in both looks, on the ground of a question */
    @Test
    fun aQuestionsVerbIsRedInBothLooks() {
        assertTrue(File("src/main/kotlin/com/myspeedpuzzling/app/QuestionButton.kt").readText().contains("R.attr.mspDanger"))
        assertReadable("light", light().getValue("mspDanger"), light().getValue("mspPage"))
        assertReadable("dark", dark().getValue("mspDanger"), dark().getValue("mspBarLift"))
    }

    /** The list behind ⋯: what deletes is red, the tick of a chosen line is a sign without a ground, "New" at its end a word */
    @Test
    fun aListBehindTheThreeDotsFollowsTheLook() {
        val code = File("src/main/kotlin/com/myspeedpuzzling/app/ActionListComponent.kt").readText()
        assertTrue("the line that deletes", code.substringAfter("if (line.danger)").substringBefore("}").contains("R.attr.mspDanger"))
        assertTrue("the tick", code.substringAfter("if (line.chosen)").substringBefore("}").contains("R.attr.mspBarTint"))
        val sheet = dark().getValue("mspBarLift")
        for (words in listOf("mspDanger", "mspBarTint", "mspCoralWords")) assertReadable(words, dark().getValue(words), sheet)
    }

    private fun buttonsAreReadable(style: String, palette: Map<String, String>) {
        val look = items(style)
        val list = theme(look, "android:alertDialogTheme")
        val ground = colour(list.getValue("android:colorBackgroundFloating"), palette)
        for (words in listOf("android:textColorPrimary", "android:textColorSecondary", "android:textColorAlertDialogListItem")) {
            assertReadable("a choice list: $words", colour(list.getValue(words), palette), ground)
        }
        for ((window, its) in mapOf(
            "android:alertDialogTheme" to "android:colorBackgroundFloating",
            "android:datePickerDialogTheme" to "android:colorBackground",
            "android:timePickerDialogTheme" to "android:colorBackground",
        )) {
            val own = theme(look, window)
            assertEquals("$window: what is chosen", "?attr/mspCoral", own["android:colorAccent"])
            val button = theme(own, "android:buttonBarButtonStyle")
            assertReadable("$window: its buttons", colour(button.getValue("android:textColor"), palette), colour(own.getValue(its), palette))
        }
    }

    /** What one of Android's windows takes: its own theme or style (named in the look), the ground and the words */
    private class Window(val theme: String?, val ground: String, val words: String = "android:textColorPrimary")

    private fun theme(look: Map<String, String>, name: String) = items(look.getValue(name).removePrefix("@style/"))

    private fun assertReadable(what: String, words: String, ground: String) {
        val ratio = contrast(words, ground)
        assertTrue("$what on its ground is %.1f to 1".format(ratio), ratio >= 4.5)
    }

    /** A style's own items: name to value */
    private fun items(style: String): Map<String, String> {
        val themes = File("src/main/res/values/themes.xml").readText()
        val body = Regex("""<style name="${Regex.escape(style)}".*?</style>""", RegexOption.DOT_MATCHES_ALL).find(themes)!!.value
        return Regex("""<item name="([\w:]+)"[^>]*>([^<]*)<""").findAll(body).associate { it.groupValues[1] to it.groupValues[2] }
    }

    /** One of our names, or a list of colours by state: its last line is the ordinary one */
    private fun colour(value: String, palette: Map<String, String>): String = when {
        value.startsWith("?attr/") -> palette.getValue(value.removePrefix("?attr/"))
        else -> colour(Regex("""android:color="([^"]+)"""").findAll(File("src/main/res/color/${value.removePrefix("@color/")}.xml").readText()).last().groupValues[1], palette)
    }

    private fun contrast(one: String, other: String): Double {
        fun light(colour: String) = listOf(0.2126, 0.7152, 0.0722).zip(colour.chunked(2)).sumOf { (weight, part) ->
            val share = part.toInt(16) / 255.0
            weight * if (share <= 0.04045) share / 12.92 else Math.pow((share + 0.055) / 1.055, 2.4)
        }
        val (dim, bright) = listOf(light(one), light(other)).sorted()
        return (bright + 0.05) / (dim + 0.05)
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
