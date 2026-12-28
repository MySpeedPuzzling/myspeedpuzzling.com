package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.w3c.dom.Element
import java.io.File
import javax.xml.parsers.DocumentBuilderFactory

class SideInsetsTest {
    @Test
    fun aPageOnTheTabBarOrTheKeyboardIsNotUnderTheNavigationBar() {
        assertFalse(SideInsets.reachesTheBottom(tabBarShown = true, keyboardShown = false))
        // The tab bar hides while the keyboard is up
        assertFalse(SideInsets.reachesTheBottom(tabBarShown = false, keyboardShown = true))
        assertFalse(SideInsets.reachesTheBottom(tabBarShown = true, keyboardShown = true))
    }

    @Test
    fun aModalScreenWithoutTheTabBarReachesTheBottom() {
        assertTrue(SideInsets.reachesTheBottom(tabBarShown = false, keyboardShown = false))
    }

    /**
     * The hosts are found among the card's own children. One level off and none gets its insets, without an error: pages
     * under the camera cutout, the Puzzled story under the navigation bar.
     */
    @Test
    fun theCardHoldsTheTabBarAndAHostForEveryTab() {
        val layout = DocumentBuilderFactory.newInstance().newDocumentBuilder().parse(File("src/main/res/layout/activity_main.xml"))
        val root = layout.documentElement
        assertEquals("@+id/root", root.getAttribute("android:id"))
        val card = children(root).single()
        assertEquals("@+id/card", card.getAttribute("android:id"))

        val hosts = children(card).filter { it.tagName == "androidx.fragment.app.FragmentContainerView" }
        assertEquals(
            listOf("home", "puzzles", "add", "community", "profile").map { "@+id/${it}_navigator_host" },
            hosts.map { it.getAttribute("android:id") }
        )
        assertEquals("@+id/bottom_nav", children(card).last().getAttribute("android:id"))
    }

    private fun children(of: Element): List<Element> =
        (0 until of.childNodes.length).mapNotNull { of.childNodes.item(it) as? Element }
}
