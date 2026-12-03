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
    fun aNullFromThePageIsNoText() {
        // A guest's avatar: no initials, no picture (Android's optString() would have said "null" - an "n" avatar)
        val json = org.json.JSONObject("""{"initials":null,"imageUrl":"","title":"Sign in","androidImage":"account"}""")
        assertNull(NavButtons.text(json, "initials"))
        assertNull(NavButtons.text(json, "imageUrl"))
        assertNull(NavButtons.text(json, "missing"))
        assertEquals("account", NavButtons.text(json, "androidImage"))
    }

    @Test
    fun aPushedScreenKeepsBack() {
        val logo = NavButtons.Button("home", "Home", "left", null, style = "logo", tab = "home")
        val avatar = NavButtons.Button("account", "More", "left", "account", style = "avatar")
        assertEquals(true, NavButtons.takesNavigationIcon(logo, atTabRoot = true))
        assertEquals(true, NavButtons.takesNavigationIcon(avatar, atTabRoot = true))
        // The Puzzles list pushed from Home (or by the Search quick action): Up stays
        assertEquals(false, NavButtons.takesNavigationIcon(logo, atTabRoot = false))
        assertEquals(false, NavButtons.takesNavigationIcon(avatar, atTabRoot = false))
        assertEquals(false, NavButtons.takesNavigationIcon(NavButtons.Button("menu", "More", "right", "menu"), atTabRoot = true))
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
