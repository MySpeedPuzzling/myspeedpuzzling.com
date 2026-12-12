package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The navigation drawer of Jan's decision (2026-12-11): ☰ always on the left (LeadingBar), the drawer's width */
class NavDrawerTest {
    // The bar a drawer shell gets (native/_nav_buttons.html.twig with `nav-drawer`)
    private val logo = NavButtons.Button("home", "Home", "left", null, style = "logo", tab = "home")
    private val drawer = NavButtons.Button("menu", "Open navigation menu", "left", "menu", style = NavButtons.DRAWER_STYLE)
    private val search = NavButtons.Button("search", "Search", "right", "search")
    private val messages = NavButtons.Button("messages", "Messages", "right", "messages", badge = 1)
    private val tabRoot = listOf(logo, drawer, search, messages)
    private val pushed = listOf(drawer, search, messages)

    @Test
    fun onATabsFirstScreenTheMenuIsTheNavigationIconWithTheLogoAfterIt() {
        val leading = NavButtons.leading(tabRoot, atTabRoot = true)!!
        assertEquals(drawer, leading.navigation)
        assertEquals(logo, leading.after)
    }

    @Test
    fun onAPushedScreenBackStaysAndTheMenuSitsRightAfterIt() {
        // Jan's own idea: several levels deep, the menu is still one tap away
        val leading = NavButtons.leading(pushed, atTabRoot = false)!!
        assertNull("Hotwire's Back keeps the navigation slot", leading.navigation)
        assertEquals(drawer, leading.after)
        // A tab-root page pushed elsewhere (the Puzzles list from Home): Back + ☰, never the logo
        assertEquals(drawer, NavButtons.leading(tabRoot, atTabRoot = false)!!.after)
    }

    @Test
    fun theMenuIsNeverAnActionOnTheRight() {
        assertEquals(listOf("search", "messages"), NavButtons.actions(tabRoot).map { it.id })
        assertEquals(listOf("search", "messages"), NavButtons.actions(pushed).map { it.id })
    }

    @Test
    fun anOlderBarHasNoLeadingMenu() {
        // The ☰ on the right (a page for a shell without `nav-drawer`, a sheet) leaves the left as it was
        val v5 = listOf(logo, search, messages, NavButtons.Button("menu", "Menu", "right", "menu"))
        assertNull(NavButtons.leading(v5, atTabRoot = true))
        assertNull(NavButtons.leading(emptyList(), atTabRoot = false))
        assertEquals(listOf("search", "messages", "menu"), NavButtons.actions(v5).map { it.id })
        // The logo keeps the navigation icon there
        assertTrue(NavButtons.takesNavigationIcon(logo, atTabRoot = true))
    }

    @Test
    fun aNewScreenPreFillsTheLeadingMenu() {
        // A tab's first screen: ☰ + logo, no logo in the old navigation-icon place
        val root = NavButtons.prefill(tabRoot, atTabRoot = true)!!
        assertNull(root.logo)
        assertEquals(drawer, root.leading!!.navigation)
        assertEquals(logo, root.leading!!.after)
        assertEquals(listOf("search", "messages"), root.actions.map { it.id })

        // A pushed screen: Back (Hotwire's) + ☰
        val deeper = NavButtons.prefill(tabRoot, atTabRoot = false)!!
        assertNull(deeper.leading!!.navigation)
        assertEquals(drawer, deeper.leading!!.after)

        // A tab root after a pushed page was the tab's last: ☰ only, the logo comes with the page
        val fromPushed = NavButtons.prefill(pushed, atTabRoot = true)!!
        assertEquals(drawer, fromPushed.leading!!.navigation)
        assertNull(fromPushed.leading!!.after)
    }

    @Test
    fun aLogoWithoutATabIsNotPreFilled() {
        // Its tap is the page's to answer, and the page is not there yet
        val untabbed = logo.copy(tab = null)
        val plan = NavButtons.prefill(listOf(untabbed, drawer), atTabRoot = true)!!
        assertNull(plan.leading!!.after)
    }

    @Test
    fun theDrawerLeavesAStripOfThePageAndStopsAt360Dp() {
        assertEquals(304f, NavDrawerWidth.of(360f))
        assertEquals(356f, NavDrawerWidth.of(412f))
        assertEquals(360f, NavDrawerWidth.of(600f))
        assertFalse(NavDrawerWidth.of(30f) < 0f)
    }

    @Test
    fun withAnimationsRemovedBackClosesTheDrawerAtOnce() {
        // "Remove animations" on API 33+: the sheet's own Back slide (a scroller, no scale) is skipped
        assertTrue(DrawerBack.closesAtOnce(animatorsEnabled = false, sdkInt = 33))
        assertTrue(DrawerBack.closesAtOnce(animatorsEnabled = false, sdkInt = 36))
        // Animations on: the predictive shrink and the slide stay
        assertFalse(DrawerBack.closesAtOnce(animatorsEnabled = true, sdkInt = 36))
        // Below 33 Back is a plain cancel already - the window's own (scaled) animation
        assertFalse(DrawerBack.closesAtOnce(animatorsEnabled = false, sdkInt = 32))
    }

    // Jan 2026-12-12: a scroll that drifted towards the edge folded the drawer
    @Test
    fun tooShortAMoveIsNotDecidedYetAndIsDecidedBeforeTheSheetCouldCapture() {
        val slop = 16f
        // A scroll's first pixels are often sideways jitter: not decided yet
        assertNull(DrawerDrag.intent(dx = -10f, dy = 2f, touchSlop = slop))
        // The sheet captures once dx alone passes a slop: by then the distance has, so the answer is there
        assertEquals(DrawerDrag.Intent.SCROLL, DrawerDrag.intent(dx = -10f, dy = 13f, touchSlop = slop))
        assertEquals(DrawerDrag.Intent.CLOSE, DrawerDrag.intent(dx = -17f, dy = 0f, touchSlop = slop))
    }

    @Test
    fun aScrollThatDriftsTowardsTheEdgeStaysAScroll() {
        assertEquals(DrawerDrag.Intent.SCROLL, DrawerDrag.intent(dx = -40f, dy = 60f, touchSlop = 16f))
        assertEquals(DrawerDrag.Intent.SCROLL, DrawerDrag.intent(dx = -40f, dy = -60f, touchSlop = 16f))
        // At 45° and at 35° it is a scroll too: only a clearly sideways swipe closes
        assertEquals(DrawerDrag.Intent.SCROLL, DrawerDrag.intent(dx = -30f, dy = 30f, touchSlop = 16f))
        assertEquals(DrawerDrag.Intent.SCROLL, DrawerDrag.intent(dx = -40f, dy = 28f, touchSlop = 16f))
    }

    @Test
    fun aClearlySidewaysSwipeClosesInEitherDirection() {
        assertEquals(DrawerDrag.Intent.CLOSE, DrawerDrag.intent(dx = -40f, dy = 10f, touchSlop = 16f))
        // Right-to-left: the drawer is on the right and closes towards it
        assertEquals(DrawerDrag.Intent.CLOSE, DrawerDrag.intent(dx = 40f, dy = -10f, touchSlop = 16f))
    }
}
