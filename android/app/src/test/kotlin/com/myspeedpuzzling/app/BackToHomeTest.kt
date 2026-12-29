package com.myspeedpuzzling.app

import androidx.activity.OnBackPressedCallback
import androidx.activity.OnBackPressedDispatcher
import org.junit.Assert.assertEquals
import org.junit.Test

class BackToHomeTest {
    private val asked = mutableListOf<String>()

    @Test
    fun everyTabButHomeGoesHomeFirst() {
        assertEquals("home", MAIN_TAB_NAMES.single { !BackToHome.holds(it) })
    }

    @Test
    fun aPushedPageIsAskedBeforeIt() {
        val dispatcher = OnBackPressedDispatcher { asked += "leaves the app" }
        val backToHome = BackToHome { asked += "home" }
        dispatcher.addCallback(backToHome)
        val pushedPage = object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                asked += "page before"
                isEnabled = false
            }
        }
        dispatcher.addCallback(pushedPage)

        backToHome.tabShown("community")
        dispatcher.onBackPressed()
        dispatcher.onBackPressed()
        backToHome.tabShown("home")
        dispatcher.onBackPressed()

        assertEquals(listOf("page before", "home", "leaves the app"), asked)
    }
}
