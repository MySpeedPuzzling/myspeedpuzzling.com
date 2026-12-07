package com.myspeedpuzzling.app

import dev.hotwire.core.turbo.visit.VisitAction
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class TabLinksTest {
    private val base = "https://myspeedpuzzling.com"

    private fun tab(location: String, action: VisitAction = VisitAction.ADVANCE, from: String = "home") =
        TabLinks.tabToSwitchTo(location, action, from, MAIN_TAB_NAMES, base)

    @Test
    fun aLinkToAnotherTabsStartUrlSwitchesToThatTab() {
        // The guest Home's "Browse puzzles without an account" (native/welcome.html.twig)
        assertEquals("puzzles", tab("$base/native/tab/puzzles"))
        assertEquals("profile", tab("$base/native/tab/profile", from = "puzzles"))
    }

    @Test
    fun everythingElseIsAnOrdinaryVisit() {
        // The tab's own start URL, a start-over's replace, a page, a query, an unknown tab, another site
        assertNull(tab("$base/native/tab/home"))
        assertNull(tab("$base/native/tab/puzzles", action = VisitAction.REPLACE))
        assertNull(tab("$base/en/puzzle"))
        assertNull(tab("$base/native/tab/puzzles?x=1"))
        assertNull(tab("$base/native/tab/settings"))
        assertNull(tab("$base/native/tab/puzzles/more"))
        assertNull(tab("https://example.com/native/tab/puzzles"))
        assertNull(tab("http://myspeedpuzzling.com:8080/native/tab/puzzles"))
        assertNull(tab("http://myspeedpuzzling.com/native/tab/puzzles"))
    }

    @Test
    fun theTabNamesAreTheStartUrlsTheServerAnswers() {
        // NativeTabController's requirement home|puzzles|add|community|profile (NativeContractTest pins it)
        assertEquals(listOf("home", "puzzles", "add", "community", "profile"), MAIN_TAB_NAMES)
        assertEquals("tab-links", TabLinksCapability.NAME)
    }
}
