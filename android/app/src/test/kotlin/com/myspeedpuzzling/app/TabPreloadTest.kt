package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.TabPreload.Step
import com.myspeedpuzzling.app.TabPreload.Tick
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class TabPreloadTest {
    @Test
    fun theTabsAreThoseOfIosAndAddIsNotOneOfThem() {
        // iOS TabPreload.tabs; Add stays lazy - a fresh form, never loaded behind the player's back
        assertEquals(listOf("puzzles", "community", "profile"), TabPreload.TABS)
        assertFalse("add" in TabPreload.TABS)
        assertFalse("home" in TabPreload.TABS)
    }

    @Test
    fun theTimingIsThatOfIos() {
        assertEquals(1_000L, TabPreload.FIRST_DELAY_MS)
        assertEquals(600L, TabPreload.SPACING_MS)
    }

    @Test
    fun aHiddenTabNeverOpenedLoads() {
        assertEquals(Step.LOAD, TabPreload.step(inFront = false, started = false, canNavigate = true, frontShowsError = false))
    }

    @Test
    fun aTabInFrontOrAlreadyStartedIsSkipped() {
        // Opened by the player, a link, a push or the widget, or restored with its pages after a recreation
        assertEquals(Step.SKIP, TabPreload.step(inFront = true, started = true, canNavigate = true, frontShowsError = false))
        assertEquals(Step.SKIP, TabPreload.step(inFront = false, started = true, canNavigate = true, frontShowsError = false))
        assertEquals(Step.SKIP, TabPreload.step(inFront = true, started = false, canNavigate = false, frontShowsError = true))
    }

    @Test
    fun nothingLoadsInTheBackgroundOrOverAnErrorScreen() {
        assertEquals(Step.WAIT, TabPreload.step(inFront = false, started = false, canNavigate = false, frontShowsError = false))
        assertEquals(Step.WAIT, TabPreload.step(inFront = false, started = false, canNavigate = true, frontShowsError = true))
    }

    @Test
    fun theFirstRenderInFrontStartsTheTabsOneAfterAnother() {
        val plan = TabPreload.Plan()
        assertEquals(TabPreload.FIRST_DELAY_MS, plan.onFrontRendered())
        // Pages rendered meanwhile start no second timer
        assertNull(plan.onFrontRendered())

        assertEquals(Tick("puzzles", TabPreload.SPACING_MS), plan.tick { Step.LOAD })
        assertNull(plan.onFrontRendered())
        assertEquals(Tick("community", TabPreload.SPACING_MS), plan.tick { Step.LOAD })
        assertEquals(Tick("profile", null), plan.tick { Step.LOAD })
        assertTrue(plan.isDone)

        // Never again: no repeated preloads
        assertNull(plan.onFrontRendered())
        assertNull(plan.onForeground())
        assertEquals(Tick(null, null), plan.tick { Step.LOAD })
    }

    @Test
    fun nothingStartsBeforeAPageRendered() {
        val plan = TabPreload.Plan()
        // Back in the foreground before the first page: the first render starts it
        assertNull(plan.onForeground())
        assertEquals(TabPreload.FIRST_DELAY_MS, plan.onFrontRendered())
    }

    @Test
    fun restoredTabsWaitForThePageInFrontAndComeOneByOne() {
        val plan = TabPreload.Plan(TabPreload.afterRestore(homeHasPages = true))
        assertNull(plan.onForeground())
        assertEquals(TabPreload.FIRST_DELAY_MS, plan.onFrontRendered())
        assertEquals(Tick("home", TabPreload.SPACING_MS), plan.tick { Step.LOAD })
        assertEquals(Tick("puzzles", TabPreload.SPACING_MS), plan.tick { Step.LOAD })
    }

    @Test
    fun afterARestoreAddWaitsForThePlayerAndHomeComesOnlyWithPages() {
        assertFalse("add" in TabPreload.afterRestore(homeHasPages = true))
        assertEquals(TabPreload.TABS, TabPreload.afterRestore(homeHasPages = false))
    }

    @Test
    fun aSkippedTabCostsNoWait() {
        val plan = TabPreload.Plan()
        plan.onFrontRendered()
        val checked = mutableListOf<String>()
        val tick = plan.tick { name -> checked += name; if (name == "puzzles") Step.SKIP else Step.LOAD }
        assertEquals(Tick("community", TabPreload.SPACING_MS), tick)
        assertEquals(listOf("puzzles", "community"), checked)
        assertEquals(Tick("profile", null), plan.tick { Step.LOAD })
    }

    @Test
    fun aTabSkippedIsNeverLoadedLater() {
        val plan = TabPreload.Plan()
        plan.onFrontRendered()
        assertEquals(Tick(null, null), plan.tick { Step.SKIP })
        assertTrue(plan.isDone)
    }

    @Test
    fun theBackgroundPausesItAndTheForegroundGoesOn() {
        val plan = TabPreload.Plan()
        plan.onFrontRendered()
        assertEquals(Tick("puzzles", TabPreload.SPACING_MS), plan.tick { Step.LOAD })

        // Home pressed: the activity drops its timer
        plan.onBackground()
        assertEquals(TabPreload.FIRST_DELAY_MS, plan.onForeground())
        assertNull(plan.onForeground())
        assertEquals(Tick("community", TabPreload.SPACING_MS), plan.tick { Step.LOAD })
    }

    @Test
    fun aTabThatMustWaitStopsTheTimerUntilTheNextPageInFront() {
        val plan = TabPreload.Plan()
        plan.onFrontRendered()
        // The page in front shows an error screen: the tab stays pending, no timer runs
        assertEquals(Tick(null, null), plan.tick { Step.WAIT })
        assertFalse(plan.isDone)

        // "Try again" brought a page
        assertEquals(TabPreload.FIRST_DELAY_MS, plan.onFrontRendered())
        assertEquals(Tick("puzzles", TabPreload.SPACING_MS), plan.tick { Step.LOAD })
    }
}
