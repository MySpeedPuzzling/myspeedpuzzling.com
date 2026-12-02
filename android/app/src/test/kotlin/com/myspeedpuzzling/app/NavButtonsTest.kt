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

class AvatarHostTest {
    @org.junit.Test
    fun onlyTheSitesOwnPicturesAreLoaded() {
        org.junit.Assert.assertTrue(NavButtons.isOwnImageHost("https://img.myspeedpuzzling.com/a.jpg", "https://myspeedpuzzling.com"))
        org.junit.Assert.assertTrue(NavButtons.isOwnImageHost("http://localhost:19100/a.jpg", "http://localhost:8092"))
        org.junit.Assert.assertFalse(NavButtons.isOwnImageHost("https://evil.example.com/a.jpg", "https://myspeedpuzzling.com"))
        org.junit.Assert.assertFalse(NavButtons.isOwnImageHost("https://myspeedpuzzling.com.evil.com/a.jpg", "https://myspeedpuzzling.com"))
        org.junit.Assert.assertFalse(NavButtons.isOwnImageHost("javascript:alert(1)", "https://myspeedpuzzling.com"))
    }
}
