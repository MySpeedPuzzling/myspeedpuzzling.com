package com.myspeedpuzzling.app

import android.os.SystemClock
import android.view.View
import android.view.ViewGroup
import androidx.fragment.app.Fragment
import androidx.navigation.NavOptions
import androidx.navigation.navOptions
import com.google.android.material.transition.MaterialSharedAxis
import dev.hotwire.core.turbo.config.PathConfigurationProperties
import dev.hotwire.core.turbo.config.context
import dev.hotwire.core.turbo.config.presentation
import dev.hotwire.core.turbo.config.uri
import dev.hotwire.core.turbo.nav.Presentation
import dev.hotwire.core.turbo.nav.PresentationContext
import dev.hotwire.core.turbo.visit.VisitAction

/**
 * Screen transitions (Jan 2026-12-11, native-chrome.md "Screen transitions"): Material's shared axis instead of Hotwire
 * Native's 500 ms fade + slide tweens (`res/anim`, HotwireDestinationAnimations). Tweens ignore the system animation
 * scale ("Remove animations" left them running) and cannot be seeked, so in-app predictive Back showed no preview.
 * AndroidX transitions (`MaterialSharedAxis`, Material's own durations and emphasized easing) are Animators underneath:
 * the system scale applies (0 = no motion) and the FragmentManager seeks them during a back gesture (API 34+).
 *
 * - a pushed page: shared axis X, forward; Back: backward (the page below comes back the way it left);
 * - a full-screen modal (the search screen, a Puzzled story): shared axis Y - it rises like the sheets do;
 * - a replace (a visit with `replace`, the same URL again, `replace` / `replace_root` in the path configuration, the
 *   tab start-over's REPLACE): no motion, the page changes in place;
 * - sheets and the drawer are dialogs: their windows' enter / exit animations (scaled by the system as well); the
 *   drawer's Back slide is a scroller no scale reaches - [MspSideSheetDialog] closes it at once with animators off;
 * - a tab switch stays instant; `clearAll` (a re-tap deeper in, a start-over) pops with the backward axis.
 *
 * Hotwire asks the screen being left for the navigation's options (`customNavigationOptions`), but a transition belongs to
 * a fragment: the screen being left sets its own exit / reenter from the [plan] and leaves the new screen's entry here,
 * keyed by its navigator and URL ([take], 2 s at most); a screen nobody announced (a tab's first screen, a restored
 * one) enters without motion.
 */
object ScreenMotion {
    enum class Motion {
        /** Forward / backward along the horizontal axis: a pushed page */
        AXIS_X,

        /** Along the vertical axis: a full-screen modal over the tab */
        AXIS_Y,

        /** The page changes in place: a replace */
        NONE,

        /** A sheet or the drawer: a dialog with its own window animation - the screen below stays */
        DIALOG,

        /** No new screen comes (a pop, clear all, refresh, a cancelled visit): nothing to announce */
        NO_SCREEN,
    }

    /**
     * What a visit from the current screen does, from what Hotwire's NavigatorRule decides with: the presentation the
     * path configuration names ("default" = Hotwire picks), the visit's action, whether the URL is the current or the
     * previous screen's, the contexts and whether the new destination is a dialog (its `uri`).
     */
    fun plan(
        currentModal: Boolean,
        newModal: Boolean,
        newIsDialog: Boolean,
        presentation: String,
        replaceAction: Boolean,
        sameAsCurrent: Boolean,
    ): Motion {
        when (presentation) {
            "pop", "clear_all", "refresh", "none" -> return Motion.NO_SCREEN
            "replace", "replace_root" -> return if (newIsDialog) Motion.DIALOG else Motion.NONE
        }
        // Leaving a modal for an ordinary page: Hotwire closes the modal (its own way back) and the page below pushes
        // the new one - announced again from there
        if (currentModal && !newModal) return Motion.AXIS_X
        if (newIsDialog) return Motion.DIALOG
        if (replaceAction || sameAsCurrent) return Motion.NONE
        if (newModal && !currentModal) return Motion.AXIS_Y
        return Motion.AXIS_X
    }

    /** The URI of a destination that is a dialog (MspWebBottomSheetFragment, MspWebSideSheetFragment) */
    fun isDialogUri(uri: String?): Boolean = uri != null && uri.startsWith("hotwire://fragment/web/modal/")

    /** The same page (a fragment or a trailing slash aside), as Hotwire tells "the current location" */
    fun sameLocation(a: String?, b: String?): Boolean {
        if (a == null || b == null) return false
        fun clean(url: String) = url.substringBefore('#').trimEnd('/')
        return clean(a) == clean(b)
    }

    private class Pending(val location: String, val motion: Motion, val at: Long)

    /** Navigator name -> the next screen's entry */
    private val pending = mutableMapOf<String, Pending>()

    /** Navigators whose next page comes without motion: it opens under the card, which moves itself (SideMenu) */
    private val still = mutableMapOf<String, Long>()

    fun standStill(navigatorName: String) {
        still[navigatorName] = SystemClock.uptimeMillis()
    }

    private fun standsStill(navigatorName: String): Boolean =
        still.remove(navigatorName)?.let { SystemClock.uptimeMillis() - it < PENDING_MILLIS } == true

    private const val PENDING_MILLIS = 2_000L

    /** Hotwire's options without its tweens: the fragments' transitions run instead */
    private val withoutTweens: NavOptions = navOptions { }

    /**
     * `customNavigationOptions` of a full-screen web screen: its own exit and reenter for this visit, the new screen's
     * entry announced; returns the options without tweens.
     */
    fun leaving(
        fragment: Fragment,
        navigatorName: String,
        currentLocation: String,
        currentProperties: PathConfigurationProperties,
        newLocation: String,
        newProperties: PathConfigurationProperties,
        action: VisitAction,
    ): NavOptions {
        val motion = planFor(currentLocation, currentProperties, newLocation, newProperties, action)
        val stands = standsStill(navigatorName)
        when (motion) {
            Motion.AXIS_X, Motion.AXIS_Y -> {
                fragment.exitTransition = if (stands) null else sharedAxis(motion, forward = true)
                fragment.reenterTransition = sharedAxis(motion, forward = false)
            }
            // Replaced: it goes without motion. Hotwire 1.4.1 never refreshes a screen in place through here - every visit
            // proposal goes through Navigator.route(), the only caller of customNavigationOptions besides a modal's
            // result, and NavigatorRule turns a visit to the current URL into REPLACE (pop + a new fragment) or, on a
            // tab's first screen, REPLACE_ROOT; the new screen sets its own Back transition (arriving). Left on, this
            // screen's return transition would slide it out backwards under the replacement.
            Motion.NONE -> {
                fragment.exitTransition = null
                fragment.returnTransition = null
            }
            Motion.DIALOG, Motion.NO_SCREEN -> Unit
        }
        announce(navigatorName, newLocation, if (stands && motion != Motion.DIALOG && motion != Motion.NO_SCREEN) Motion.NONE else motion)
        return withoutTweens
    }

    /** `customNavigationOptions` of a sheet or the drawer: a dialog has no fragment transition, only the next screen's entry */
    fun leavingDialog(
        navigatorName: String,
        currentLocation: String,
        currentProperties: PathConfigurationProperties,
        newLocation: String,
        newProperties: PathConfigurationProperties,
        action: VisitAction,
    ): NavOptions {
        announce(navigatorName, newLocation, planFor(currentLocation, currentProperties, newLocation, newProperties, action))
        return withoutTweens
    }

    /**
     * A full-screen web screen is created: it enters as it was announced (else without motion - a tab's first screen),
     * and leaves by Back along its own axis.
     *
     * [navigatorName] is asked only for a screen created fresh. A screen Android restores after it ended the app in the
     * background is created inside `NavigatorHost.onCreate` - before Hotwire sets the host's navigator - so reading
     * `navigator` there throws (ANDROID-9: the app crashed on every return after the system ended it, 2026-12-12).
     */
    fun arriving(fragment: Fragment, navigatorName: () -> String, location: String, modal: Boolean, restored: Boolean) {
        val entry = entryFor(restored, navigatorName, location)
        fragment.enterTransition = entry?.let { sharedAxis(it, forward = true) }
        fragment.returnTransition = sharedAxis(if (modal) Motion.AXIS_Y else Motion.AXIS_X, forward = false)
        fragment.exitTransition = sharedAxis(Motion.AXIS_X, forward = true)
        fragment.reenterTransition = sharedAxis(Motion.AXIS_X, forward = false)
    }

    /** The whole screen moves as one (the bar with the page), not each view of it on its own */
    fun asOneGroup(view: View) {
        (view as? ViewGroup)?.isTransitionGroup = true
    }

    private fun planFor(
        currentLocation: String,
        currentProperties: PathConfigurationProperties,
        newLocation: String,
        newProperties: PathConfigurationProperties,
        action: VisitAction,
    ): Motion = plan(
        currentModal = currentProperties.context == PresentationContext.MODAL,
        newModal = newProperties.context == PresentationContext.MODAL,
        newIsDialog = isDialogUri(newProperties.uri?.toString()),
        presentation = newProperties.presentation.takeIf { it != Presentation.DEFAULT }?.name?.lowercase() ?: "default",
        replaceAction = action == VisitAction.REPLACE,
        sameAsCurrent = sameLocation(currentLocation, newLocation),
    )

    private fun announce(navigatorName: String, location: String, motion: Motion) {
        when (motion) {
            Motion.AXIS_X, Motion.AXIS_Y, Motion.NONE -> pending[navigatorName] = Pending(location, motion, SystemClock.uptimeMillis())
            Motion.DIALOG, Motion.NO_SCREEN -> Unit
        }
    }

    /** A restored screen has no entry and never asks for its navigator's name (it may not exist yet) */
    fun entryFor(restored: Boolean, navigatorName: () -> String, location: String): Motion? =
        if (restored) null else take(navigatorName(), location)

    /** The entry announced for this screen, once; null = no motion */
    private fun take(navigatorName: String, location: String): Motion? {
        val entry = pending[navigatorName] ?: return null
        if (!sameLocation(entry.location, location)) return null
        pending.remove(navigatorName)
        if (SystemClock.uptimeMillis() - entry.at > PENDING_MILLIS) return null
        return entry.motion.takeIf { it == Motion.AXIS_X || it == Motion.AXIS_Y }
    }

    private fun sharedAxis(motion: Motion, forward: Boolean): MaterialSharedAxis =
        MaterialSharedAxis(if (motion == Motion.AXIS_Y) MaterialSharedAxis.Y else MaterialSharedAxis.X, forward)
}
