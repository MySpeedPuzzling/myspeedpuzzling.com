package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.Look.Page
import com.myspeedpuzzling.app.Look.Setting
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** The table of dark-mode.md "Which look a screen has". The iPhone's LookTests has the same rows */
class LookTest {
    private fun look(page: Page, light: Boolean = false, kept: Setting? = Setting.DARK, phone: Boolean = false) =
        Look.of(page, addressIsLight = light, remembered = kept, phoneIsDark = phone)

    @Test
    fun theAddressWinsOverEverything() {
        assertEquals(Look.LIGHT, look(Page.Loading, light = true))
        assertEquals(Look.LIGHT, look(Page.Said(Setting.DARK, false), light = true, phone = true))
    }

    @Test
    fun aPageThatStaysLightIsLight() = assertEquals(Look.LIGHT, look(Page.Said(Setting.DARK, true), phone = true))

    @Test
    fun aSilentPageIsLight() = assertEquals(Look.LIGHT, look(Page.Silent, phone = true))

    @Test
    fun whileAPageLoadsTheLastSettingHolds() {
        assertEquals(Look.DARK, look(Page.Loading))
        assertEquals(Look.LIGHT, look(Page.Loading, kept = Setting.LIGHT, phone = true))
        assertEquals(Look.DARK, look(Page.Loading, kept = Setting.AUTO, phone = true))
        assertEquals("never told anything", Look.LIGHT, look(Page.Loading, kept = null, phone = true))
    }

    @Test
    fun thePagesOwnSettingWinsOverTheKeptOne() {
        assertEquals(Look.LIGHT, look(Page.Said(Setting.LIGHT, false), phone = true))
        assertEquals(Look.LIGHT, look(Page.Said(Setting.AUTO, false), phone = false))
        assertEquals(Look.DARK, look(Page.Said(Setting.AUTO, false), kept = Setting.LIGHT, phone = true))
        assertEquals(Look.DARK, look(Page.Said(Setting.DARK, false), kept = null))
    }

    private fun kept(page: Page, light: Boolean = false) =
        Look.remember(page, addressIsLight = light, remembered = Setting.DARK)

    @Test
    fun whatIsRemembered() {
        assertEquals(Setting.DARK, kept(Page.Loading))
        assertEquals(Setting.AUTO, kept(Page.Said(Setting.AUTO, false)))
        assertEquals("only this page is light, the choice stands", Setting.AUTO, kept(Page.Said(Setting.AUTO, true)))
        assertNull("closed on the server: the next start is light", kept(Page.Silent))
        assertEquals("a page light on purpose may be silent", Setting.DARK, kept(Page.Silent, light = true))
    }

    @Test
    fun aPageHeardBeforeTheNewestChoiceGoesByTheNewest() {
        assertEquals(Page.Said(Setting.LIGHT, false), Look.newest(Page.Said(Setting.AUTO, false), Setting.LIGHT))
        assertEquals("a page that stays light says so itself", Page.Said(Setting.DARK, true), Look.newest(Page.Said(Setting.AUTO, true), Setting.DARK))
        assertEquals(Page.Said(Setting.AUTO, false), Look.newest(Page.Said(Setting.AUTO, false), null))
        assertEquals(Page.Silent, Look.newest(Page.Silent, Setting.DARK))
    }

    @Test
    fun whatAPageSays() {
        assertEquals(Page.Said(Setting.AUTO, false), Look.said("auto", ""))
        assertEquals(Page.Said(Setting.DARK, true), Look.said("dark", "light"))
        assertNull(Look.said("sepia", ""))
        assertNull(Look.said(null, null))
    }
}
