package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.ScreenMotion.Motion
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** Material's shared axis instead of Hotwire's tweens (ScreenMotion): which motion a visit gets */
class ScreenMotionTest {
    private fun plan(
        currentModal: Boolean = false,
        newModal: Boolean = false,
        newIsDialog: Boolean = false,
        presentation: String = "default",
        replaceAction: Boolean = false,
        sameAsCurrent: Boolean = false,
    ) = ScreenMotion.plan(currentModal, newModal, newIsDialog, presentation, replaceAction, sameAsCurrent)

    @Test
    fun aPushedPageMovesAlongTheHorizontalAxis() {
        assertEquals(Motion.AXIS_X, plan())
        // Within a full-screen modal (a story's next page) as well
        assertEquals(Motion.AXIS_X, plan(currentModal = true, newModal = true))
    }

    @Test
    fun aReplaceChangesThePageInPlace() {
        // A visit with `replace` (profile sub-tabs, the Add flow's result, the tab start-over), the same URL again
        assertEquals(Motion.NONE, plan(replaceAction = true))
        assertEquals(Motion.NONE, plan(sameAsCurrent = true))
        // The path configuration's replace / replace_root (the signed-out landing)
        assertEquals(Motion.NONE, plan(presentation = "replace"))
        assertEquals(Motion.NONE, plan(presentation = "replace_root"))
        assertEquals(Motion.NONE, plan(currentModal = true, presentation = "replace_root"))
    }

    @Test
    fun aFullScreenModalRisesAlongTheVerticalAxis() {
        // The search screen, a Puzzled story
        assertEquals(Motion.AXIS_Y, plan(newModal = true))
    }

    @Test
    fun sheetsAndTheDrawerAnimateTheirOwnWindows() {
        assertEquals(Motion.DIALOG, plan(newModal = true, newIsDialog = true))
        // From one sheet to another (the menu's sign-in link)
        assertEquals(Motion.DIALOG, plan(currentModal = true, newModal = true, newIsDialog = true))
        assertEquals(Motion.DIALOG, plan(newModal = true, newIsDialog = true, replaceAction = true))
    }

    @Test
    fun leavingAModalForAPageIsAnnouncedAsAPush() {
        // A tapped link in the drawer or the search screen: the modal closes, the page below pushes the page
        assertEquals(Motion.AXIS_X, plan(currentModal = true, newModal = false))
        assertEquals(Motion.AXIS_X, plan(currentModal = true, newModal = false, sameAsCurrent = true))
    }

    @Test
    fun noNewScreenNoAnnouncement() {
        for (presentation in listOf("pop", "clear_all", "refresh", "none")) {
            assertEquals(presentation, Motion.NO_SCREEN, plan(presentation = presentation))
        }
    }

    @Test
    fun theDialogDestinationsAreTheModalWebFragments() {
        assertTrue(ScreenMotion.isDialogUri("hotwire://fragment/web/modal/sheet"))
        assertTrue(ScreenMotion.isDialogUri("hotwire://fragment/web/modal/drawer"))
        assertFalse(ScreenMotion.isDialogUri("hotwire://fragment/web"))
        assertFalse(ScreenMotion.isDialogUri("hotwire://fragment/search"))
        assertFalse(ScreenMotion.isDialogUri(null))
    }

    @Test
    fun theSamePageIgnoresAnAnchorAndATrailingSlash() {
        assertTrue(ScreenMotion.sameLocation("https://x/en/hub", "https://x/en/hub#feed"))
        assertTrue(ScreenMotion.sameLocation("https://x/en/hub/", "https://x/en/hub"))
        assertFalse(ScreenMotion.sameLocation("https://x/en/hub", "https://x/en/puzzle"))
        assertFalse(ScreenMotion.sameLocation(null, "https://x/en/puzzle"))
    }

    /**
     * ANDROID-9 (2026-12-12): a screen Android restores after it ended the app in the background is created before
     * Hotwire sets its navigator - asking for the navigator's name there crashed the app on every such return
     */
    @Test
    fun aRestoredScreenNeverAsksForItsNavigator() {
        val entry = ScreenMotion.entryFor(restored = true, navigatorName = { throw UninitializedPropertyAccessException("lateinit property navigator has not been initialized") }, location = "https://example.test/en/puzzle")
        assertEquals(null, entry)
    }

    @Test
    fun aFreshScreenAsksForItsNavigatorOnce() {
        var asked = 0
        ScreenMotion.entryFor(restored = false, navigatorName = { asked++; "home" }, location = "https://example.test/en/puzzle")
        assertEquals(1, asked)
    }
}
