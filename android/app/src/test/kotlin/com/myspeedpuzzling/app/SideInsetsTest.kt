package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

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
}
