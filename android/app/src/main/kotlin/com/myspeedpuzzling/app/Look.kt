package com.myspeedpuzzling.app

/**
 * Light or dark: which look a screen has, and what the app remembers (docs/features/mobile-apps/dark-mode.md "The contract
 * between page and shell"). Pure, LookTest; the iPhone's twin is `Look.swift` with the same table of cases.
 */
enum class Look {
    LIGHT, DARK;

    /** The choice made on this phone, as the page sends it */
    enum class Setting(val word: String) {
        AUTO("auto"), LIGHT("light"), DARK("dark");

        companion object {
            fun of(word: String?): Setting? = entries.firstOrNull { it.word == word }
        }
    }

    /** What is known about the page in front */
    sealed interface Page {
        /** Still on its way, or loaded a moment ago: nothing changes on the screen yet */
        data object Loading : Page

        /** Loaded, and its HTML has no word on the look: a page from before the dark look, or the look is closed on the server */
        data object Silent : Page

        /** Its `connect` came */
        data class Said(val setting: Setting, val staysLight: Boolean) : Page
    }

    companion object {
        fun of(page: Page, addressIsLight: Boolean, remembered: Setting?, phoneIsDark: Boolean): Look = when {
            addressIsLight -> LIGHT
            page is Page.Said -> if (page.staysLight) LIGHT else resolve(page.setting, phoneIsDark)
            page is Page.Silent -> LIGHT
            else -> resolve(remembered ?: Setting.LIGHT, phoneIsDark)
        }

        /** The setting to keep for the next page and the next start, null = never told anything */
        fun remember(page: Page, addressIsLight: Boolean, remembered: Setting?): Setting? = when (page) {
            Page.Loading -> remembered
            Page.Silent -> if (addressIsLight) remembered else null
            is Page.Said -> page.setting
        }

        /**
         * The choice is the phone's, not the page's: one heard before the newest choice, in another tab or below in a stack,
         * goes by the newest
         */
        fun newest(page: Page, remembered: Setting?): Page =
            if (page is Page.Said && remembered != null) page.copy(setting = remembered) else page

        /** The `connect` of a page; null when it is not one of ours to read (a word a later site may add) */
        fun said(setting: String?, page: String?): Page.Said? =
            Setting.of(setting)?.let { Page.Said(it, staysLight = page == "light") }

        /**
         * What a page of ours says of itself, read from its own HTML: `none` = no word in it, else the choice in the cookie and
         * whether the page stays light. The same as the bridge component says (native/_appearance.html.twig, native_appearance.js)
         */
        const val QUESTION = "(function(){var e=document.querySelector('[data-native-appearance-page-value]');if(!e)return 'none';" +
            "var c=('; '+document.cookie).match(/; msp_look=(light|dark)(?:;|$)/);" +
            "return (c?c[1]:'auto')+(e.getAttribute('data-native-appearance-page-value')==='light'?' light':'')})()"

        /** The page's answer to QUESTION as a WebView hands it over, a text in quotes; null for everything else: as if it had not answered */
        fun answered(answer: String?): Page? {
            if (answer == null || answer.length < 2 || !answer.startsWith('"') || !answer.endsWith('"')) return null
            val text = answer.substring(1, answer.length - 1)
            if (text == "none") return Page.Silent
            val words = text.split(" ")
            if (words.size > 2 || words.getOrElse(1) { "light" } != "light") return null
            return said(words[0], words.getOrNull(1))
        }

        private fun resolve(setting: Setting, phoneIsDark: Boolean): Look = when (setting) {
            Setting.AUTO -> if (phoneIsDark) DARK else LIGHT
            Setting.LIGHT -> LIGHT
            Setting.DARK -> DARK
        }
    }
}
