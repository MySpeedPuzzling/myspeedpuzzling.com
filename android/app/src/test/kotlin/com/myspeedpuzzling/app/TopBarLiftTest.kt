package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

/** The top bar's Material 3 scroll state (TopBarLift, F14 - docs/features/mobile-apps/native-chrome.md "Glass top bar"). */
class TopBarLiftTest {
    @Test
    fun theBarLiftsAsSoonAsThePageScrolls() {
        assertFalse(TopBarLift.isLifted(0))
        assertTrue(TopBarLift.isLifted(1))
        assertTrue(TopBarLift.isLifted(4000))
        // An overscroll at the top (negative) is still the top
        assertFalse(TopBarLift.isLifted(-12))
    }

    @Test
    fun whiteAtRestTheSitesLightGreyWhenLifted() {
        assertEquals(R.attr.mspPage, TopBarLift.colorNameFor(false))
        assertEquals("FFFFFF", PaletteTest.light()["mspPage"])
        assertEquals(R.attr.mspBarLift, TopBarLift.colorNameFor(true))
        assertEquals("F3F5F9", PaletteTest.light()["mspBarLift"])
    }

    /** A docked strip takes the bar's grey (the web's `html.native-top-bar-lift`): both are the site's $gray-200, there by its job `$fill`, in the strip by `$bar-lifted` */
    @Test
    fun theDockedStripIsTheSameGreyAsTheLiftedBar() {
        val grey = "#" + PaletteTest.light().getValue("mspBarLift")
        val variables = File("../../assets/styles/_variables.scss").readText()
        assertTrue(Regex("""\${'$'}gray-200:\s+$grey""", RegexOption.IGNORE_CASE).containsMatchIn(variables))
        val native = File("../../assets/styles/_native-app.scss").readText()
        assertTrue("the strip CSS keys off the shell's capability", native.contains("html.native-top-bar-lift"))
        val strip = native.substringAfter("html.native-top-bar-lift {").substringBefore("}")
        assertTrue(strip.contains("background: \$bar-lifted;"))
        // Its own name, so the dark look can give it another grey; in the light it is the site's $fill
        assertTrue(Regex("""\${'$'}bar-lifted:\s+\${'$'}fill\b""").containsMatchIn(native))
        val jobs = File("../../assets/styles/_colours.scss").readText()
        assertTrue(Regex("""\${'$'}fill:\s+\${'$'}gray-200\b""").containsMatchIn(jobs))
    }

    @Test
    fun theBarHasNoHairlineAnyMore() {
        val fragments = File("src/main/kotlin/com/myspeedpuzzling/app/MspWebFragments.kt").readText()
        assertFalse(fragments.contains("top_bar_hairline"))
        assertTrue(fragments.contains("TopBarLift.rest("))
        assertTrue(fragments.contains("TopBarLift.attach("))
        assertTrue(fragments.contains("TopBarLift.detach("))
        // A page back at its top without a scroll event must not keep a lifted bar
        assertTrue(fragments.contains("TopBarLift.sync("))
    }
}
