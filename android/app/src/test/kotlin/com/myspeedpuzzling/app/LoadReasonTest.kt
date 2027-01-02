package com.myspeedpuzzling.app

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The error screen says only what its checks show (LoadReason.kt). Mirrors ios/MySpeedPuzzlingTests/LoadReasonTests.swift */
class LoadReasonTest {
    @Test
    fun theReasonFollowsFromTheAnswers() {
        fun reason(online: Boolean, server: LoadReason.Answer, edge: Boolean, internet: Boolean) =
            LoadReason.decide(online, server, edge, internet)
        assertEquals(LoadReason.OFFLINE, reason(false, LoadReason.Answer.NONE, edge = false, internet = false))
        assertEquals(LoadReason.CONNECTION, reason(true, LoadReason.Answer.NONE, edge = false, internet = false))
        assertEquals(LoadReason.SERVER, reason(true, LoadReason.Answer.NONE, edge = true, internet = true))
        assertEquals(LoadReason.SERVER, reason(true, LoadReason.Answer.NONE, edge = true, internet = false))
        assertEquals(LoadReason.TROUBLE, reason(true, LoadReason.Answer.BROKEN, edge = false, internet = false))
        assertEquals(LoadReason.PAGE, reason(true, LoadReason.Answer.WORKS, edge = false, internet = false))
        // A filter that blocks only us: not "our side"
        assertEquals(LoadReason.UNCLEAR, reason(true, LoadReason.Answer.NONE, edge = false, internet = true))
        // Android says offline and something answers all the same: never "offline"
        assertEquals(LoadReason.PAGE, reason(false, LoadReason.Answer.WORKS, edge = false, internet = false))
    }

    @Test
    fun onlyCloudflaresOwnAnswerCounts() {
        assertTrue(LoadReason.isCloudflares(200, "fl=1\nh=img.myspeedpuzzling.com\n"))
        assertFalse(LoadReason.isCloudflares(404, "nginx"))
        assertFalse(LoadReason.isCloudflares(200, "<html>Sign in</html>"))
    }

    @Test
    fun anAnswerOfOurs() {
        assertEquals(LoadReason.Answer.NONE, LoadReason.answer(null))
        assertEquals(LoadReason.Answer.WORKS, LoadReason.answer(200))
        assertEquals(LoadReason.Answer.WORKS, LoadReason.answer(403))
        assertEquals(LoadReason.Answer.BROKEN, LoadReason.answer(503))
    }

    @Test
    fun theChecksSlowDownAndSpread() {
        assertEquals(listOf(15_000L, 30_000L, 60_000L, 60_000L), listOf(0, 1, 2, 50).map { LoadRecheck.pauseMs(it, spread = 1.0) })
        assertTrue((0 until 20).map { LoadRecheck.pauseMs(0) }.toSet().size > 1)
    }

    @Test
    fun aPageLoadsAgainByItselfNeverInALoop() {
        LoadAutoRetry.forget()
        val page = "https://myspeedpuzzling.com/en/hub"
        fun wait(seconds: Int, afterOutage: Boolean) = LoadAutoRetry.waitMs(page, afterOutage, now = seconds * 1_000L)
        assertEquals(0L, wait(0, afterOutage = false))
        LoadAutoRetry.tried(page, now = 0)
        // Failed again although the server answered all the time: the player decides
        assertNull(wait(20, afterOutage = false))
        assertEquals(0L, wait(121, afterOutage = false))
        // The server was away meanwhile: once more, not at once
        assertEquals(40_000L, wait(20, afterOutage = true))
        assertEquals(0L, wait(61, afterOutage = true))
        LoadAutoRetry.tried(page, now = 61_000)
        LoadAutoRetry.tried(page, now = 125_000)
        assertNull("three in ten minutes", wait(400, afterOutage = true))
        assertEquals(0L, wait(800, afterOutage = true))
        LoadAutoRetry.forget()
    }

    /** "Try again" after a 599: the server was there, no second load by itself. Every other error screen keeps its rescue */
    @Test
    fun tryAgainWithASlowServerIsTheOnlyTry() {
        val page = "https://myspeedpuzzling.com/en/hub"
        for (kind in ErrorKind.entries) {
            LoadAutoRetry.forget()
            LoadAutoRetry.triedByHand(page, kind, now = 0)
            val slow = kind == ErrorKind.SLOW
            assertEquals(kind.key, if (slow) null else 0L, LoadAutoRetry.waitMs(page, afterOutage = false, now = 16_000))
            // The server away meanwhile: it still comes back by itself
            assertEquals(kind.key, if (slow) 44_000L else 0L, LoadAutoRetry.waitMs(page, afterOutage = true, now = 16_000))
            assertEquals(kind.key, 0L, LoadAutoRetry.waitMs(page, afterOutage = false, now = 120_000))
        }
        LoadAutoRetry.forget()
    }

    @Test
    fun aTryNothingEndsIsGivenUpOnlyWhileItIsSeen() {
        val lost = LostTry()
        repeat(LostTry.LIMIT_SECONDS - 1) { assertFalse(lost.tick(shown = true, limited = false)) }
        repeat(200) { assertFalse("another tab, the app left", lost.tick(shown = false, limited = false)) }
        // A slow first page that still comes in has its own limit
        assertFalse(lost.tick(shown = true, limited = true))
        repeat(LostTry.LIMIT_SECONDS - 1) { assertFalse(lost.tick(shown = true, limited = false)) }
        assertTrue(lost.tick(shown = true, limited = false))
    }

    /** The two apps say the same, in every language */
    @Test
    fun theTextsAreTheIosTexts() {
        val android = File("src/main/res")
        val ios = File("../../ios/MySpeedPuzzling")
        for (language in listOf("en", "cs", "de", "es", "fr", "ja")) {
            val folder = if (language == "en") "values" else "values-$language"
            val strings = Regex("<string name=\"(msp_reason_[a-z_]+|msp_loading_slow)\">(.*?)</string>")
                .findAll(File(android, "$folder/strings.xml").readText())
                .associate { it.groupValues[1] to it.groupValues[2].replace("\\'", "'").replace("\\\"", "\"").replace("&amp;", "&") }
            val expected = Regex("^\"((?:error\\.reason|error\\.mail|loading\\.slow)[^\"]*)\" = \"((?:[^\"\\\\]|\\\\.)*)\";", RegexOption.MULTILINE)
                .findAll(File(ios, "$language.lproj/Localizable.strings").readText())
                .associate { it.groupValues[1] to it.groupValues[2].replace("\\\"", "\"") }
            assertNotEquals(0, expected.size)
            assertEquals(language, expected.values.sorted(), strings.values.sorted())
        }
    }
}
