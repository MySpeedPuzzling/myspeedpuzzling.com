package com.myspeedpuzzling.app

import android.util.Log
import dev.hotwire.core.turbo.visit.VisitProposal
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.navigator.NavigatorConfiguration
import dev.hotwire.navigation.routing.Router

/**
 * Drops a visit whose navigator has no navigation graph, instead of letting Hotwire crash on it (#707,
 * docs/features/mobile-apps/keyboard.md §2, STATUS.md known issue 15).
 *
 * Hotwire Native Android 1.4.1 `Navigator.route()` builds a `NavigatorRule`, which reads `NavController.graph` without
 * checking `Navigator.isReady()`: "You must call setGraph() before calling getGraph()". The WebView proposes visits by
 * itself (`shouldOverrideUrlLoading`, a cold-boot redirect of a `/native/tab/` start URL), and a proposal can reach a
 * navigator whose host has no graph - not built yet, or gone with an activity recreation (the old activity's host is
 * unregistered in its onDestroy, the callback was already queued). Play vitals showed it on Samsung phones in normal
 * use (2026-12-08/09), not only on the density change it was first found with.
 *
 * Hotwire asks the route decision handlers before it builds the rule (`Navigator.getRouteDecision`), so this one wraps
 * all of ours: no graph → CANCEL (nothing is drawn for that navigator, so nobody waits for the visit); otherwise the
 * first of [handlers] that matches decides, exactly as Hotwire's own Router does. The route decision is the only hook
 * in front of the crash without a fork (V1-PLAN: no fork).
 */
class RouteWhenReadyDecisionHandler(
    private val handlers: List<Router.RouteDecisionHandler>,
    private val hasGraph: (NavigatorConfiguration, HotwireActivity) -> Boolean = RouteWhenReady::hasGraph
) : Router.RouteDecisionHandler {
    override val name = "route-when-ready"

    override fun matches(proposal: VisitProposal, configuration: NavigatorConfiguration): Boolean = true

    override fun handle(proposal: VisitProposal, configuration: NavigatorConfiguration, activity: HotwireActivity): Router.Decision {
        val graphReady = hasGraph(configuration, activity)
        val decision = RouteWhenReady.decide(graphReady, handlers, proposal, configuration) { handler ->
            handler.handle(proposal, configuration, activity)
        }
        // The crash report's trail (ShellTrail): every proposal by its path template, the drops marked
        if (graphReady) {
            ShellTrail.visitProposed(configuration.name, proposal.location, proposal.options.action.name.lowercase(), decision.name.lowercase())
        } else {
            ShellTrail.visitDropped(configuration.name, proposal.location)
        }
        return decision
    }
}

object RouteWhenReady {
    private const val TAG = "RouteWhenReady"

    /**
     * No graph: CANCEL, and none of [handlers] runs (no browser opened, no tab switched for a dead navigator).
     * Else the first handler that matches decides, as Hotwire's Router - none matching is CANCEL there too.
     */
    fun decide(
        graphReady: Boolean,
        handlers: List<Router.RouteDecisionHandler>,
        proposal: VisitProposal,
        configuration: NavigatorConfiguration,
        handle: (Router.RouteDecisionHandler) -> Router.Decision
    ): Router.Decision {
        if (!graphReady) {
            Log.w(TAG, "Visit dropped: navigator '${configuration.name}' has no navigation graph")
            return Router.Decision.CANCEL
        }
        val handler = handlers.firstOrNull { it.matches(proposal, configuration) } ?: return Router.Decision.CANCEL
        return handle(handler)
    }

    /**
     * The activity's host for this navigator exists and its NavController has a graph - what NavigatorRule reads.
     * A host the activity no longer knows (destroyed with a recreation) counts as none.
     */
    fun hasGraph(configuration: NavigatorConfiguration, activity: HotwireActivity): Boolean {
        val host = activity.delegate.findNavigatorHost(configuration.navigatorHostId) ?: return false
        return try {
            host.navController.graph
            true
        } catch (e: IllegalStateException) {
            false
        }
    }
}
