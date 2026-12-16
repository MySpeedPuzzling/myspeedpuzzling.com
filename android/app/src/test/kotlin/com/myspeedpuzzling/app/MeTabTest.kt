package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** A tap on Me from another tab shows the Me menu - the same table as iOS MeTabTests */
class MeTabTest {
    @Test
    fun onlyMeLeftDeeperInGoesBackToItsMenu() {
        assertTrue(MeTab.asks(left = "profile", shown = "puzzles", atMenu = false))
        // The menu is there already: it stays as it was scrolled
        assertFalse(MeTab.asks(left = "profile", shown = "puzzles", atMenu = true))
        assertFalse(MeTab.asks(left = "profile", shown = "profile", atMenu = false))
        for (tab in listOf("home", "puzzles", "add", "community")) {
            assertFalse(tab, MeTab.asks(left = tab, shown = "profile", atMenu = false))
        }
    }

    @Test
    fun notOverWorkThatIsNotSaved() {
        assertFalse(MeTab.goesBackToTheMenu(answer = "true", inFront = false, canNavigate = true))
        // No unsaved work, a page that is gone, no answer
        for (answer in listOf("false", "null", null)) {
            assertTrue(MeTab.goesBackToTheMenu(answer = answer, inFront = false, canNavigate = true))
        }
    }

    @Test
    fun notWhenMeIsInFrontAgainOrTheAppWasLeft() {
        assertFalse(MeTab.goesBackToTheMenu(answer = "false", inFront = true, canNavigate = true))
        assertFalse(MeTab.goesBackToTheMenu(answer = "false", inFront = false, canNavigate = false))
    }

    @Test
    fun theQuestionIsTheWebsitesFunction() {
        // assets/native_unsaved_work.js
        assertTrue(MeTab.QUESTION.contains("window.mspHasUnsavedWork()"))
    }
}
