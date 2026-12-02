package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class NavButtonsTest {
    @Test
    fun leftButtonsComeFirst() {
        val buttons = listOf(
            NavButtons.Button("more", "More", "right", "more"),
            NavButtons.Button("share", "Share", "left", "share"),
        )

        assertEquals(listOf("share", "more"), NavButtons.ordered(buttons).map { it.id })
    }

    @Test
    fun unknownIconsFallBackToTheTitle() {
        assertEquals(R.drawable.ic_nav_scan, NavButtons.iconFor("scan"))
        assertNull(NavButtons.iconFor("evil"))
        assertNull(NavButtons.iconFor(null))
    }
}
