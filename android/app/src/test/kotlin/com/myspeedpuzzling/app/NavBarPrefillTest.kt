package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assert.assertNull
import org.junit.Test

class NavBarPrefillTest {
    // The v5 bar of a signed-in player (native/_nav_buttons.html.twig)
    private val logo = NavButtons.Button("home", "Home", "left", null, style = "logo", tab = "home")
    private val search = NavButtons.Button("search", "Search", "right", "search")
    private val messages = NavButtons.Button("messages", "Messages", "right", "messages", badge = 2, badgeLabel = "Messages, unread: %count%")
    private val bell = NavButtons.Button("notifications", "Notifications", "right", "notifications", badge = 0)
    private val menu = NavButtons.Button("menu", "Menu", "right", "menu")
    private val v5 = listOf(logo, search, messages, bell, menu)

    @Test
    fun aNewScreenStartsWithTheTabsLastActions() {
        val plan = NavButtons.prefill(v5, atTabRoot = false)!!
        assertEquals(listOf("search", "messages", "notifications", "menu"), plan.actions.map { it.id })
        // A pushed screen keeps Hotwire's Up
        assertNull(plan.logo)
    }

    @Test
    fun theTabsFirstScreenAlsoGetsTheLogo() {
        assertEquals(logo, NavButtons.prefill(v5, atTabRoot = true)!!.logo)
    }

    @Test
    fun olderLayoutsAreNotPrefilled() {
        // A picture to load or a search field in the middle: wait for the page
        val avatar = NavButtons.Button("account", "More", "left", "account", style = "avatar")
        val field = NavButtons.Button("search", "Search", "center", "search")
        assertNull(NavButtons.prefill(listOf(avatar, search), atTabRoot = true))
        assertNull(NavButtons.prefill(listOf(field, menu), atTabRoot = false))
    }

    @Test
    fun anEmptyBarPrefillsNothing() {
        assertNull(NavButtons.prefill(emptyList(), atTabRoot = false))
        // Only a logo, on a pushed screen: nothing to show
        assertNull(NavButtons.prefill(listOf(logo), atTabRoot = false))
    }

    @Test
    fun thePagesSameActionsKeepThePrefilledItems() {
        val prefilled = NavButtons.prefill(v5, atTabRoot = false)!!.actions
        assertTrue(NavButtons.sameActions(prefilled, NavButtons.actions(v5)))
        // A new count is the same bar: the badge redraws from NavBadgeStore
        assertTrue(NavButtons.sameActions(prefilled, NavButtons.actions(v5.map { if (it.id == "messages") it.copy(badge = 3) else it })))
        // A guest's bar (Sign in instead of Messages and Bell) is another one: rebuilt
        val signIn = NavButtons.Button("sign-in", "Sign in", "right", null, style = "text")
        assertFalse(NavButtons.sameActions(prefilled, NavButtons.actions(listOf(logo, search, signIn, menu))))
        // A badge that appears or goes is another bar too
        assertFalse(NavButtons.sameActions(prefilled, NavButtons.actions(v5.map { if (it.id == "notifications") it.copy(badge = null) else it })))
    }

    @Test
    fun aTabNeverShownStartsWithAnotherTabRootsBar() {
        NavBarPrefill.forget()
        assertNull(NavBarPrefill.buttonsFor("add"))

        // Home's root, then a pushed Home page (no logo)
        NavBarPrefill.remember("home", v5)
        NavBarPrefill.remember("home", v5.drop(1))
        // The Add tab's first tap (lazy, never preloaded): a tab root's bar, logo included - not the empty white bar
        assertEquals(v5, NavBarPrefill.buttonsFor("add"))
        assertEquals(logo, NavButtons.prefill(NavBarPrefill.buttonsFor("add")!!, atTabRoot = true)!!.logo)
        // A tab's own last bar wins
        assertEquals(v5.drop(1), NavBarPrefill.buttonsFor("home"))

        // Signed in / out: nothing of the old bar is kept
        NavBarPrefill.forget()
        assertNull(NavBarPrefill.buttonsFor("add"))
        assertNull(NavBarPrefill.buttonsFor("home"))
    }

    @Test
    fun aHiddenPageTheAppLoadedNeverBecomesAnotherTabsBar() {
        NavBarPrefill.forget()
        val guest = listOf(logo, NavButtons.Button("sign-in", "Sign in", "right", null, style = "text"), menu)
        NavBarPrefill.remember("home", v5)
        // A preloaded tab's late page from before the sign-in: its own tab keeps it, no other tab starts with it
        NavBarPrefill.remember("puzzles", guest, shared = false)
        assertEquals(guest, NavBarPrefill.buttonsFor("puzzles"))
        assertEquals(v5, NavBarPrefill.buttonsFor("add"))
        NavBarPrefill.forget()
    }
}
