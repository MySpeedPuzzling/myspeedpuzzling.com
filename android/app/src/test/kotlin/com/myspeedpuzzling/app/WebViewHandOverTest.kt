package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.WebViewHandOver.Holder
import org.junit.Assert.assertEquals
import org.junit.Test

class WebViewHandOverTest {
    @Test
    fun onlyAStoppedScreenGivesUpTheWebView() {
        // The restored page screen after a process death: stopped, still the WebView's parent - the blank tab
        assertEquals(true, WebViewHandOver.shouldTake(Holder.STOPPED_SCREEN))
        // Hotwire detached it before the navigation (the normal case), it is already here, or a started screen still
        // shows it (its own tab, a page under a sheet), or a parent we cannot place: left alone
        assertEquals(false, WebViewHandOver.shouldTake(Holder.NONE))
        assertEquals(false, WebViewHandOver.shouldTake(Holder.SELF))
        assertEquals(false, WebViewHandOver.shouldTake(Holder.STARTED_SCREEN))
        assertEquals(false, WebViewHandOver.shouldTake(Holder.UNKNOWN))
        // A sheet over the page, back from the background: the page starts first while the sheet is not started yet -
        // the sheet keeps its page
        assertEquals(false, WebViewHandOver.shouldTake(Holder.SHEET))
    }
}
