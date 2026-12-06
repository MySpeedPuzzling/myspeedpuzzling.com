package com.myspeedpuzzling.app

import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.turbo.config.PathConfigurationProperties
import dev.hotwire.core.turbo.visit.VisitAction
import dev.hotwire.core.turbo.visit.VisitOptions
import dev.hotwire.core.turbo.visit.VisitProposal
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.navigator.Navigator
import dev.hotwire.navigation.navigator.NavigatorConfiguration
import dev.hotwire.navigation.routing.Router

/**
 * The add-a-time flow in the apps (docs/features/mobile-apps/native-chrome.md WP13, Jan 2026-12-02): after saving,
 * Back never shows the emptied form, and the Add tab never strands on a result page. Mirrors
 * ios/MySpeedPuzzling/AddFlow.swift:
 *
 * - a result page (path property `form_result`) replaces the form it came from - unless that form is the tab's root
 *   (the Add tab): then it is pushed, so the tab's root stays a form;
 * - the form (path property `add_form`) opened inside the Add tab starts the tab over with it as the root; elsewhere a
 *   form opened from a result page replaces it;
 * - re-tapping the Add tab from a pushed page starts it over; on its root form it scrolls to the top (F11, MainActivity).
 *
 * Old shells ignore both properties and push as before.
 */
class AddFlowRouteDecisionHandler : Router.RouteDecisionHandler {
    override val name = "add-flow"

    override fun matches(proposal: VisitProposal, configuration: NavigatorConfiguration): Boolean =
        AddFlow.consumeBypass(proposal.location).not() &&
            proposal.options.action == VisitAction.ADVANCE &&
            (proposal.properties.isTrue("form_result") || proposal.properties.isTrue("add_form"))

    override fun handle(proposal: VisitProposal, configuration: NavigatorConfiguration, activity: HotwireActivity): Router.Decision {
        val navigator = activity.delegate.currentNavigator ?: return Router.Decision.NAVIGATE
        val topLocation = navigator.currentDestination?.location
        val topIsResult = topLocation != null && Hotwire.config.pathConfiguration.properties(topLocation).isTrue("form_result")

        when (AddFlow.decide(
            isAddForm = proposal.properties.isTrue("add_form"),
            isAddTab = AddFlow.isAddTab(configuration.startLocation),
            atRoot = navigator.isAtStartDestination(),
            topIsResult = topIsResult
        )) {
            // Back to the tab's root form - its restore visit loads it fresh; a form for one puzzle goes on top of it.
            // (A replace of the visible tab's root leaves it blank in Hotwire Android 1.4.1, so never that.)
            AddFlow.Move.NEW_ROOT -> navigator.clearAll {
                if (AddFlow.isForOnePuzzle(proposal.location)) {
                    AddFlow.bypass(proposal.location)
                    navigator.route(proposal.location, proposal.options)
                }
            }
            AddFlow.Move.REPLACE -> navigator.route(proposal.location, VisitOptions(action = VisitAction.REPLACE))
            AddFlow.Move.PUSH -> {
                AddFlow.bypass(proposal.location)
                navigator.route(proposal.location, proposal.options)
            }
        }

        return Router.Decision.CANCEL
    }

    private fun PathConfigurationProperties.isTrue(name: String) = this[name] == true
}

/** The decisions of the add flow (JVM-tested). */
object AddFlow {
    enum class Move { PUSH, REPLACE, NEW_ROOT }

    private var bypassLocation: String? = null

    fun isAddTab(startLocation: String) = startLocation.trimEnd('/').endsWith("/native/tab/add")

    private val uuid = Regex("[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}")

    /** The add form for one puzzle (`/en/puzzle-add/{puzzleId}`), not the tab's own blank form. */
    fun isForOnePuzzle(location: String) =
        uuid.matches(location.substringBefore('?').substringBefore('#').trimEnd('/').substringAfterLast('/'))

    enum class Reselect { RELOAD, ROOT_TAP, POP_TO_ROOT }

    /**
     * What re-tapping the tab in front does (Navigator.reselect; iOS twin `TabRetap` in AddFlow.swift): deeper in, back
     * to the root (Add's root form loads fresh - the recap after a save); on the root the page's re-tap link (the Me
     * tab's You page → the own profile, F9) or else back to the top - the Add form too (F11: nothing typed is lost);
     * Add's root showing anything but the form (a guest's gate, or the stopwatch a quick action's gate went on to after
     * signing in - [incomingMove]) starts the tab over from its start URL.
     */
    fun reselect(isAddTab: Boolean, atRoot: Boolean, rootIsAddForm: Boolean): Reselect = when {
        !atRoot -> Reselect.POP_TO_ROOT
        isAddTab && !rootIsAddForm -> Reselect.RELOAD
        else -> Reselect.ROOT_TAP
    }

    /**
     * On a tab's root: the page's `[data-native-tab-retap]` link, tapped as the player would (Turbo routes it - pushed on
     * the tab), else smooth to the top like a native list; a page already at the top stays as it is (no reload: a typed
     * search survives). A link to another origin is ignored (only the site's own pages are re-tap targets).
     */
    const val ROOT_TAP =
        "(function(){var a=document.querySelector('a[data-native-tab-retap][href]');" +
            "if(a&&a.origin===location.origin){a.click()}else{window.scrollTo({top:0,behavior:'smooth'})}})()"

    /** A quick action's URL (`/native/shortcut/<name>`, NativeShortcutController) */
    fun isQuickAction(url: String) = url.substringBefore('?').contains("/native/shortcut/")

    /**
     * How a link, push or quick action opened from outside goes into its settled tab (MainActivity.routeWhenTabSettled):
     * pushed - except a quick action into the Add tab whose only screen is not the add form, i.e. a guest's sign-in gate:
     * it replaces that screen. Pushed, a guest's Add / Stopwatch quick action put a second gate (`for=stopwatch` - its
     * own words, and the stopwatch after signing in) over the tab's own, and Back showed the first. The routed URL
     * redirects to the gate, so the tab keeps one. Signed in, the root is the add form: the stopwatch is pushed over it.
     */
    fun incomingMove(url: String, isAddTab: Boolean, atRoot: Boolean, rootIsAddForm: Boolean): Move =
        if (isQuickAction(url) && isAddTab && atRoot && !rootIsAddForm) Move.REPLACE else Move.PUSH

    fun decide(isAddForm: Boolean, isAddTab: Boolean, atRoot: Boolean, topIsResult: Boolean): Move = when {
        isAddForm && isAddTab -> Move.NEW_ROOT
        isAddForm && topIsResult -> Move.REPLACE
        isAddForm -> Move.PUSH
        atRoot -> Move.PUSH
        else -> Move.REPLACE
    }

    /** The next proposal of this location is ours (routed by the handler itself): let it through once. */
    @Synchronized
    fun bypass(location: String) {
        bypassLocation = location
    }

    @Synchronized
    fun consumeBypass(location: String): Boolean {
        if (bypassLocation != location) return false
        bypassLocation = null
        return true
    }
}

/**
 * Re-tapping a tab (MainActivity, AddFlow.reselect): deeper in, back to the root (its restore visit loads it fresh -
 * Hotwire's `reset()` leaves the visible tab blank in 1.4.1); on the root the page's re-tap link or the top (R2-6, F9,
 * F11 - Hotwire's clearAll does nothing there); Add's root that is not the form starts over from the tab's start URL
 * ([startOver]: MainActivity's start-over in front, which waits for a running visit).
 */
fun Navigator.reselect(startLocation: String, startOver: () -> Unit) {
    val atRoot = isAtStartDestination()
    val isAddTab = AddFlow.isAddTab(startLocation)
    // The WebView's own URL: the tab's root after its start redirect (only asked on Add's root)
    val rootIsAddForm = isAddTab && atRoot &&
        session.webView.url?.let { Hotwire.config.pathConfiguration.properties(it)["add_form"] == true } == true

    when (AddFlow.reselect(isAddTab = isAddTab, atRoot = atRoot, rootIsAddForm = rootIsAddForm)) {
        AddFlow.Reselect.RELOAD -> startOver()
        AddFlow.Reselect.ROOT_TAP -> session.webView.evaluateJavascript(AddFlow.ROOT_TAP, null)
        AddFlow.Reselect.POP_TO_ROOT -> clearAll()
    }
}
