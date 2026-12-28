package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The menu under the card without a screen: where things are on the way, what a finger means, where ☰ shows */
class SideMenuMotionTest {
    private val motion = SideMenuMotion.forScreen(widthPx = 1080, density = 3f)

    @Test
    fun theCardLeavesAStripOfThePage() {
        assertEquals(864f, motion.width, 0.01f)
        assertEquals("never wider than 340 dp", 1020f, SideMenuMotion.forScreen(widthPx = 1800, density = 3f).width, 0.01f)
    }

    @Test
    fun closedNothingIsMovedOpenTheMenuStandsAtTheEdge() {
        assertEquals(0f, motion.cardOffset(0f), 0f)
        assertEquals(0f, motion.dimming(0f), 0f)
        assertTrue(motion.menuOffset(0f) < 0f)
        assertEquals(motion.width, motion.cardOffset(1f), 0f)
        assertEquals(0f, motion.menuOffset(1f), 0f)
    }

    @Test
    fun theCardFollowsTheFingerAndStopsAtItsEnds() {
        assertEquals(0.5f, motion.progress(1f, -432f), 0.001f)
        assertEquals(1f, motion.progress(1f, 50f), 0f)
        assertEquals(0f, motion.progress(0.2f, -900f), 0f)
    }

    @Test
    fun onlyAClearWayLeftClosesAScrollStaysAScroll() {
        assertTrue(SideMenuMotion.closes(-40f, 10f, slop = 24f))
        assertFalse(SideMenuMotion.closes(-40f, 35f, slop = 24f))
        assertFalse(SideMenuMotion.closes(-20f, 0f, slop = 24f))
        assertFalse(SideMenuMotion.closes(40f, 0f, slop = 24f))
    }

    @Test
    fun aThrowDecidesElseTheNearerEnd() {
        assertFalse(SideMenuMotion.opens(0.9f, -0.9f))
        assertTrue(SideMenuMotion.opens(0.1f, 0.9f))
        assertTrue(SideMenuMotion.opens(0.6f, -0.1f))
        assertFalse(SideMenuMotion.opens(0.4f, 0.1f))
    }

    @Test
    fun aFastThrowArrivesSoonerThanASlowOne() {
        val slow = motion.slide(1f, 0f, speed = 0f, density = 3f)
        val fast = motion.slide(1f, 0f, speed = 12f, density = 3f)
        assertEquals(SideMenuMotion.TAP_MS, slow.durationMs)
        assertTrue(fast.durationMs < slow.durationMs)
        assertTrue(fast.durationMs >= 140)
        assertEquals("already there", 0L, motion.slide(1f, 1f, speed = 3f, density = 3f).durationMs)
    }

    @Test
    fun theBackGestureShowsPartOfTheWay() {
        assertEquals(1f, SideMenuMotion.duringBack(0f), 0f)
        assertEquals(0.6f, SideMenuMotion.duringBack(1f), 0.001f)
    }

    // ☰

    private val sign = NavButtons.Button("menu", "More", "left", "menu", style = "side-menu")
    private val logo = NavButtons.Button("home", "Home", "left", null, style = "logo", tab = "home")
    private val search = NavButtons.Button("search", "Search", "right", "search")
    private val bar = listOf(sign, logo, search)

    @Test
    fun theSignShowsOnlyOnATabsFirstPageAndNeverInAdd() {
        val leading = NavButtons.leading(bar, atTabRoot = true)!!
        assertEquals(sign, leading.navigation)
        assertEquals(logo, leading.after)
        assertNull(NavButtons.leading(bar, atTabRoot = false))
        assertNull(NavButtons.leading(bar, atTabRoot = true, inAdd = true))
        assertEquals(sign, NavButtons.prefill(bar, atTabRoot = true)!!.leading!!.navigation)
        assertNull(NavButtons.prefill(bar, atTabRoot = false)!!.leading)
        assertEquals("Add keeps its logo", logo, NavButtons.prefill(bar, atTabRoot = true, inAdd = true)!!.logo)
    }

    @Test
    fun theSignIsNeverAnActionOnTheRight() {
        assertEquals(listOf("search"), NavButtons.actions(bar).map { it.id })
        assertEquals(listOf("search"), NavButtons.actions(listOf(sign.copy(side = "right"), search)).map { it.id })
    }

    // Addresses

    private val site = "https://myspeedpuzzling.com"

    @Test
    fun theMenusOwnAddressStaysInTheMenu() {
        assertTrue(SideMenuUrls.isMenu("$site/native/side-menu", site))
        assertTrue(SideMenuUrls.isMenu("$site/native/cs/side-menu", site))
        assertFalse(SideMenuUrls.isMenu("$site/en/faq", site))
        assertFalse(SideMenuUrls.isMenu("https://example.com/native/side-menu", site))
    }

    @Test
    fun onlyAPageOfOursOpensUnderTheCard() {
        fun opens(url: String, modal: Boolean = false, externally: Boolean = false) =
            SideMenuUrls.opensUnderTheCard(url, site, modal, externally)
        assertTrue(opens("$site/en/faq"))
        assertFalse("a sheet comes over the closed card", opens("$site/en/login", modal = true))
        assertFalse(opens("$site/en/export", externally = true))
        assertFalse(opens("https://www.instagram.com/myspeedpuzzling"))
    }

    /** The app names the menu to the site, whose switch decides who gets the ☰ that opens it */
    @Test
    fun theMenuIsInThisBuild() = assertTrue(BuildConfig.SIDE_MENU)
}
