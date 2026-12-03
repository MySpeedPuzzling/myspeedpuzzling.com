package com.myspeedpuzzling.app

import android.view.View
import com.google.android.material.bottomsheet.BottomSheetBehavior
import com.google.android.material.bottomsheet.BottomSheetDialog
import dev.hotwire.core.turbo.errors.VisitError
import dev.hotwire.navigation.destinations.HotwireDestinationDeepLink
import dev.hotwire.navigation.fragments.HotwireWebBottomSheetFragment
import dev.hotwire.navigation.fragments.HotwireWebFragment

/**
 * The app's web screens: Hotwire's own, with our error screen (ErrorScreen: localized text and "Try again") and a
 * visit-error beacon. Registered for the two URIs the path configuration serves (MspApplication).
 */
@HotwireDestinationDeepLink(uri = "hotwire://fragment/web")
class MspWebFragment : HotwireWebFragment() {
    // The top bar shows no title text (Jan 2026-12-02 - the page's <h1> is the title): Hotwire would write the page
    // title into the toolbar after every visit, also behind a sheet. NavButtonComponent sets a title itself where a
    // page still asks for one (an older layout).
    override fun shouldObserveTitleChanges() = false

    override fun createErrorView(error: VisitError): View =
        ErrorScreen.create(layoutInflater, error) { refresh(displayProgress = true) }

    override fun onVisitErrorReceived(location: String, error: VisitError) {
        VisitErrorBeacon.send(location, error)
        super.onVisitErrorReceived(location, error)
    }
}

@HotwireDestinationDeepLink(uri = "hotwire://fragment/web/modal/sheet")
class MspWebBottomSheetFragment : HotwireWebBottomSheetFragment() {
    // A sheet opens fully instead of its half-height peek (the sign-in form's fields were cut off). In portrait Material
    // lifts the sheet above the keyboard; in landscape the keyboard still covers the focused field (#531 item c, open:
    // STATUS.md polish) - adjustResize does nothing in the edge-to-edge sheet window
    override fun onStart() {
        super.onStart()
        val sheet = dialog as? BottomSheetDialog ?: return
        sheet.behavior.skipCollapsed = true
        sheet.behavior.state = BottomSheetBehavior.STATE_EXPANDED
    }

    override fun createErrorView(error: VisitError): View =
        ErrorScreen.create(layoutInflater, error) { refresh(displayProgress = true) }

    override fun onVisitErrorReceived(location: String, error: VisitError) {
        VisitErrorBeacon.send(location, error)
        super.onVisitErrorReceived(location, error)
    }
}
