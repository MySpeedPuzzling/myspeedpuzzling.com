package com.myspeedpuzzling.app

import dev.hotwire.core.turbo.visit.VisitOptions
import dev.hotwire.core.turbo.visit.VisitProposal
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.navigator.NavigatorConfiguration
import dev.hotwire.navigation.routing.Router
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class RouteWhenReadyTest {
    private val configuration = NavigatorConfiguration("home", "https://myspeedpuzzling.com/native/tab/home", 1)
    private val proposal = VisitProposal("https://myspeedpuzzling.com/en/puzzle", VisitOptions(), HashMap(), null)

    private class Handler(
        override val name: String,
        private val match: Boolean,
        val decision: Router.Decision
    ) : Router.RouteDecisionHandler {
        override fun matches(proposal: VisitProposal, configuration: NavigatorConfiguration) = match
        override fun handle(proposal: VisitProposal, configuration: NavigatorConfiguration, activity: HotwireActivity) = decision
    }

    private fun decide(graphReady: Boolean, vararg handlers: Handler): Pair<Router.Decision, List<String>> {
        val ran = mutableListOf<String>()
        val decision = RouteWhenReady.decide(graphReady, handlers.toList(), proposal, configuration) { handler ->
            ran += handler.name
            (handler as Handler).decision
        }
        return decision to ran
    }

    @Test
    fun aNavigatorWithoutAGraphDropsTheVisitAndRunsNoHandler() {
        // The crash of #707: NavigatorRule would read NavController.graph - nothing may run for that navigator
        val (decision, ran) = decide(false, Handler("navigate", true, Router.Decision.NAVIGATE))
        assertEquals(Router.Decision.CANCEL, decision)
        assertTrue(ran.isEmpty())
    }

    @Test
    fun withAGraphTheFirstMatchingHandlerDecidesAsHotwiresRouter() {
        val (navigate, ranNavigate) = decide(
            true,
            Handler("cancel-browser", false, Router.Decision.CANCEL),
            Handler("navigate", true, Router.Decision.NAVIGATE),
            Handler("cancel-later", true, Router.Decision.CANCEL)
        )
        assertEquals(Router.Decision.NAVIGATE, navigate)
        assertEquals(listOf("navigate"), ranNavigate)

        val (cancel, ranCancel) = decide(true, Handler("cancel-browser", true, Router.Decision.CANCEL))
        assertEquals(Router.Decision.CANCEL, cancel)
        assertEquals(listOf("cancel-browser"), ranCancel)
    }

    @Test
    fun noMatchingHandlerCancelsAsHotwiresRouter() {
        val (decision, ran) = decide(true, Handler("navigate", false, Router.Decision.NAVIGATE))
        assertEquals(Router.Decision.CANCEL, decision)
        assertTrue(ran.isEmpty())
    }

    @Test
    fun theGuardMatchesEveryProposal() {
        // It must be the one handler Hotwire asks, so it sees every visit before NavigatorRule is built
        assertTrue(RouteWhenReadyDecisionHandler(emptyList()).matches(proposal, configuration))
    }
}
