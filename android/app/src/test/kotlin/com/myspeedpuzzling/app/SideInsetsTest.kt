package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Test

class SideInsetsTest {
    @Test
    fun aPageOnTheTabBarOrTheKeyboardIsNotUnderTheNavigationBar() {
        assertEquals(0, SideInsets.bottomPassedOn(navigationBar = 126, tabBarShown = true, keyboardShown = false))
        // The tab bar hides while the keyboard is up
        assertEquals(0, SideInsets.bottomPassedOn(navigationBar = 126, tabBarShown = false, keyboardShown = true))
    }

    @Test
    fun aModalScreenWithoutTheTabBarKeepsTheInset() {
        assertEquals(126, SideInsets.bottomPassedOn(navigationBar = 126, tabBarShown = false, keyboardShown = false))
    }
}
