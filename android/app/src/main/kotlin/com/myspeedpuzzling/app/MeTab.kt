package com.myspeedpuzzling.app

/**
 * A tap on Me from another tab always shows the Me menu (docs/features/mobile-apps/native-chrome.md "Me always opens the
 * menu", Jan 2026-12-16; iOS twin MeTab.swift). Every other tab keeps its place.
 *
 * The bottom bar tells of a tap only once the tab is shown, so the pages over the menu go as soon as the player **left** Me
 * (MainActivity.backToTheMenuOnceLeft): hidden, no old page for a moment, no slide, and the menu has loaded by the time Me
 * is tapped. Not over work that is not saved: the page in front is asked first (assets/native_unsaved_work.js).
 */
object MeTab {
    const val NAME = "profile"

    /** A website without the function answers false */
    const val QUESTION = "typeof window.mspHasUnsavedWork==='function'&&window.mspHasUnsavedWork()===true"

    /** The page is asked: the player went from Me, deeper in than its menu, to another tab */
    fun asks(left: String, shown: String, atMenu: Boolean): Boolean = left == NAME && shown != NAME && !atMenu

    /**
     * The page answered ([answer]: JSON, "null" from a page that is gone). Not when Me is in front again - a link may be
     * opening a page there - nor when the activity cannot navigate (the app was left at that moment)
     */
    fun goesBackToTheMenu(answer: String?, inFront: Boolean, canNavigate: Boolean): Boolean =
        answer != "true" && !inFront && canNavigate
}
