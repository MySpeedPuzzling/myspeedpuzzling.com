package com.myspeedpuzzling.app

import androidx.activity.OnBackPressedCallback

/**
 * System Back on another tab's first page goes to Home, and only from Home out of the app - as Android's own apps with a
 * bottom bar do. Whatever else wants Back is asked before: something open over the page or unsaved (HeldBack), a pushed
 * page (Hotwire). The tab left behind stays as it was.
 *
 * Must be added while the activity is being created and without a lifecycle owner: the callback added last is asked
 * first, and Hotwire's joins the queue at every start of the activity.
 */
class BackToHome(private val goHome: () -> Unit) : OnBackPressedCallback(false) {
    override fun handleOnBackPressed() = goHome()

    /** At Home it does not exist for the system, so leaving the app keeps Android's preview of it (predictive back) */
    fun tabShown(name: String) {
        isEnabled = holds(name)
    }

    companion object {
        const val HOME = "home"

        fun holds(tab: String): Boolean = tab != HOME
    }
}
