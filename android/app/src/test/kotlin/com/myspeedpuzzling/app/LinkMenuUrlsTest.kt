package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** The long-press link menu's decisions (LinkMenuComponent.kt; iOS LinkMenuTests) */
class LinkMenuUrlsTest {
    private val base = "https://myspeedpuzzling.com"

    private fun offers(url: String, off: Set<String> = emptySet()) =
        LinkMenuUrls.offersMenu(url, base) { link -> off.any { link.endsWith(it) } }

    @Test
    fun aLinkToAPageOfTheSiteOrAnotherSiteGetsTheMenu() {
        assertTrue(offers("https://myspeedpuzzling.com/en/puzzle/018d0003-0000-0000-0000-000000000001"))
        assertTrue(offers("https://example.com/some/page"))
        assertTrue(offers("http://example.com/"))
    }

    @Test
    fun onlyWebAddressesGetIt() {
        assertFalse(offers("mailto:support@myspeedpuzzling.com"))
        assertFalse(offers("tel:+420123456789"))
        assertFalse(offers("javascript:void(0)"))
        assertFalse(offers("com.myspeedpuzzling.app:/native-auth?token=x"))
        assertFalse(offers("not a url"))
    }

    @Test
    fun thePathConfigurationSwitchesItOffForTheSitesOwnLinksOnly() {
        assertFalse(offers("https://myspeedpuzzling.com/logout", off = setOf("/logout")))
        assertTrue(offers("https://example.com/logout", off = setOf("/logout")))
        assertTrue(offers("https://myspeedpuzzling.com:8443/logout", off = setOf("/logout")))
    }

    @Test
    fun theSharedAddressLeavesOutTheAppsFlowParameters() {
        assertEquals(
            "https://myspeedpuzzling.com/en/player/abc",
            LinkMenuUrls.shareable("https://myspeedpuzzling.com/en/player/abc?return=/en/puzzle/x&return_title=Puzzle", base)
        )
        assertEquals(
            "https://myspeedpuzzling.com/en/puzzles?search=moon",
            LinkMenuUrls.shareable("https://myspeedpuzzling.com/en/puzzles?search=moon&return=/en/hub", base)
        )
        assertEquals(
            "https://myspeedpuzzling.com/en/events?x=1#upcoming",
            LinkMenuUrls.shareable("https://myspeedpuzzling.com/en/events?return=a&x=1#upcoming", base)
        )
        assertEquals("https://myspeedpuzzling.com/en/events#upcoming", LinkMenuUrls.shareable("https://myspeedpuzzling.com/en/events#upcoming", base))
        assertEquals("https://example.com/a?return=b", LinkMenuUrls.shareable("https://example.com/a?return=b", base))
    }

    @Test
    fun theSheetShowsTheAddressWithoutItsScheme() {
        assertEquals("myspeedpuzzling.com/en/puzzle/1", LinkMenuUrls.displayAddress("https://myspeedpuzzling.com/en/puzzle/1"))
        assertEquals("localhost:8080/en/puzzles?search=moon", LinkMenuUrls.displayAddress("http://localhost:8080/en/puzzles?search=moon"))
    }

    @Test
    fun aLinksOwnActionsKeepOnlyTitledAddressesOfTheSiteAtMostThree() {
        fun action(title: String, url: String) = LinkMenuUrls.PageAction(title, url, "add")
        val add = action("Add solving", "https://myspeedpuzzling.com/en/puzzle/x/add")
        val start = action(" Start solving ", "https://myspeedpuzzling.com/en/stopwatch/x")

        assertEquals(
            listOf(add, start.copy(title = "Start solving")),
            LinkMenuUrls.pageActions(
                listOf(
                    add,
                    action("", "https://myspeedpuzzling.com/en/puzzle/x"),
                    action("Elsewhere", "https://example.com/en/puzzle/x/add"),
                    action("Script", "javascript:alert(1)"),
                    action("Other port", "https://myspeedpuzzling.com:8443/en/puzzle/x"),
                    action("Very long ".repeat(10), "https://myspeedpuzzling.com/en/puzzle/x"),
                    start,
                ),
                base,
            ),
        )
        assertEquals(3, LinkMenuUrls.pageActions(List(5) { add }, base).size)
        assertEquals(emptyList<LinkMenuUrls.PageAction>(), LinkMenuUrls.pageActions(emptyList(), base))
    }
}
