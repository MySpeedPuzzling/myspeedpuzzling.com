package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File
import java.util.zip.ZipFile

/** What our lines do in a page: NativePageCacheScriptTest::testTheAppKeepsThePageWithoutTheWebsitesScript */
class AnswerStaysInPageTest {
    private val ours = File("src/main/assets/${AnswerStaysInPage.ASSET}").readText()

    private val library = File(checkNotNull(System.getProperty("hotwire.library")))

    private val hotwires = ZipFile(library).use { packed ->
        packed.getInputStream(packed.getEntry("assets/js/turbo.js")).bufferedReader().readText()
    }

    /** After an update of Hotwire: read its turbo.js again before this test is changed (what changed in 1.5.0 is in the docs) */
    @Test
    fun hotwiresScriptIsStillTheOneOurLinesFit() {
        val version = library.name.removePrefix("core-").removeSuffix(".aar")
        assertTrue("the library read here ($version) is the one built in", File("build.gradle.kts").readText().contains("implementation(\"dev.hotwire:core:$version\")"))

        assertEquals("made once", 2, hotwires.split(AnswerStaysInPage.ADAPTER_MADE).size)
        assertTrue("registered after it was made", hotwires.indexOf(AnswerStaysInPage.ADAPTER_MADE) < hotwires.lastIndexOf("setup()"))

        for (used in listOf(
            "visitProposedToLocation(location, options) {",
            "visitLocationWithOptionsAndRestorationIdentifier(location, optionsJSON, restorationIdentifier) {",
            "let options = JSON.parse(optionsJSON)",
            "Turbo.navigator.startVisit(location, restorationIdentifier, options)",
            "TurboSession.visitProposedToLocation(location.toString(), JSON.stringify(options))"
        )) assertTrue(used, hotwires.contains(used))
    }

    @Test
    fun ourLinesStandBetweenTheAdapterAndItsRegistration() {
        val script = AnswerStaysInPage.into(hotwires) { ours }

        val made = script.indexOf(AnswerStaysInPage.ADAPTER_MADE)
        val added = script.indexOf(ours)
        assertTrue(made in 0 until added)
        assertTrue(added < script.indexOf("const setup"))
        assertEquals("nothing else changed", hotwires, script.replace(";\n$ours\n;", ""))
    }

    @Test
    fun everyOtherScriptStaysAsItIs() {
        for (other in listOf("window.turboNative == null", ShownAgain.SCRIPT, "", "x".repeat(200_000) + AnswerStaysInPage.ADAPTER_MADE)) {
            assertEquals(other, AnswerStaysInPage.into(other) { error("not read for it") })
        }

        assertEquals("our file is missing", hotwires, AnswerStaysInPage.into(hotwires) { null })
        assertNotNull(ours)
    }
}
