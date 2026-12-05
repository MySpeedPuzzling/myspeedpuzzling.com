package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.IncomingRouting.Step
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import java.io.File

class IncomingRoutingTest {
    @Test
    fun theTabInFrontIsNeverSelectedAgain() {
        // Re-selecting it fires the reselect listener, which pops the tab to its root while the link is routed: blank page
        assertFalse(IncomingRouting.needsTabSelection(currentIndex = 1, targetIndex = 1))
        assertTrue(IncomingRouting.needsTabSelection(currentIndex = 0, targetIndex = 1))
    }

    @Test
    fun everyProgrammaticTabSelectionSkipsTheTabInFront() {
        // A re-select fires the reselect listener (AddFlow.reselect: pop, or the page's re-tap link - the You page would
        // push the own profile), so each selectTab in the activity is guarded by needsTabSelection (landAtHome, links,
        // the logo)
        val lines = File("src/main/kotlin/com/myspeedpuzzling/app/MainActivity.kt").readLines()
        val calls = lines.indices.filter { lines[it].contains("bottomNavigationController.selectTab(") }
        assertTrue(calls.isNotEmpty())
        for (index in calls) {
            val guard = lines.subList(maxOf(0, index - 3), index).any { it.contains("IncomingRouting.needsTabSelection(") }
            assertTrue("MainActivity.kt:${index + 1} selects a tab without IncomingRouting.needsTabSelection", guard)
        }
    }

    @Test
    fun routesOnceTheTabShowsAFinishedRealPage() {
        assertEquals(Step.ROUTE, step(visitLocation = "https://myspeedpuzzling.com/en/puzzle"))
        // A pushed page in front (the second link into the same tab) is a real page too
        assertEquals(Step.ROUTE, step(visitLocation = "https://myspeedpuzzling.com/en/puzzle/018d0003-0000-0000-0000-000000000001"))
    }

    @Test
    fun waitsForANeverOpenedTabToFinishItsStartRedirect() {
        assertEquals(Step.WAIT, step(visitLocation = "https://myspeedpuzzling.com/native/tab/puzzles"))
        assertEquals(Step.WAIT, step(visitLocation = null))
        assertEquals(Step.WAIT, step(progress = 70))
        assertEquals(Step.WAIT, step(sessionReady = false))
        assertEquals(Step.WAIT, step(navigatorReady = false))
        // The tab switch has not landed yet
        assertEquals(Step.WAIT, step(frontTab = "home"))
    }

    @Test
    fun afterTwentySecondsRoutesIfStillInFrontElseDrops() {
        val last = IncomingRouting.MAX_ATTEMPTS
        assertEquals(Step.ROUTE, step(progress = 50, attempt = last))
        assertEquals(Step.DROP, step(frontTab = "community", attempt = last))
        assertEquals(Step.DROP, step(frontTab = null, attempt = last))
    }

    private fun step(
        frontTab: String? = "puzzles",
        navigatorReady: Boolean = true,
        sessionReady: Boolean = true,
        progress: Int = 100,
        visitLocation: String? = "https://myspeedpuzzling.com/en/puzzle",
        attempt: Int = 0
    ) = IncomingRouting.step(frontTab, "puzzles", navigatorReady, sessionReady, progress, visitLocation, attempt)
}
