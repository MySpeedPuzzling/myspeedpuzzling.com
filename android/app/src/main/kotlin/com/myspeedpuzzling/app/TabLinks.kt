package com.myspeedpuzzling.app

import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.turbo.visit.VisitAction
import dev.hotwire.core.turbo.visit.VisitProposal
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.destinations.HotwireDestination
import dev.hotwire.navigation.navigator.NavigatorConfiguration
import dev.hotwire.navigation.routing.Router
import java.net.URI
import java.net.URISyntaxException

/**
 * A link on a page to another tab's start URL (`/native/tab/<name>`) switches to that tab, as a tap on the tab bar would,
 * instead of opening the tab's page inside the tab the link was on (docs/features/mobile-apps/native-chrome.md "Links to
 * a tab", Known issue #11: the guest Home's "Browse puzzles without an account" opened the puzzle list inside Home). The
 * tab shows its first screen (MainActivity.selectTabNamed - the logo's way to Home). The server links a tab's start URL
 * only for shells advertising [TabLinksCapability]; older shells get the page's own URL and push it as before.
 * Mirrors ios/MySpeedPuzzling/TabLinks.swift.
 */
object TabLinks {
    /**
     * The tab a link proposed in the tab [fromTab] switches to: a plain link (advance) to exactly another tab's start
     * URL on our site - null for anything else (the tab's own start URL, a start-over's replace, a query, another host)
     */
    fun tabToSwitchTo(location: String, action: VisitAction, fromTab: String, tabs: List<String>, baseUrl: String): String? {
        if (action != VisitAction.ADVANCE) return null
        val uri = try { URI(location) } catch (e: URISyntaxException) { return null }
        val base = try { URI(baseUrl) } catch (e: URISyntaxException) { return null }
        if (uri.scheme != base.scheme || uri.host == null || uri.host != base.host || uri.port != base.port || uri.rawQuery != null) return null
        val name = uri.rawPath?.removePrefix("/native/tab/")?.takeIf { it != uri.rawPath } ?: return null
        return name.takeIf { it in tabs && it != fromTab }
    }
}

class TabLinksRouteDecisionHandler : Router.RouteDecisionHandler {
    override val name = "tab-links"

    override fun matches(proposal: VisitProposal, configuration: NavigatorConfiguration): Boolean =
        tabFor(proposal, configuration) != null

    override fun handle(proposal: VisitProposal, configuration: NavigatorConfiguration, activity: HotwireActivity): Router.Decision {
        val tab = tabFor(proposal, configuration) ?: return Router.Decision.NAVIGATE
        val main = activity as? MainActivity ?: return Router.Decision.NAVIGATE
        main.selectTabNamed(tab)
        return Router.Decision.CANCEL
    }

    private fun tabFor(proposal: VisitProposal, configuration: NavigatorConfiguration): String? = TabLinks.tabToSwitchTo(
        location = proposal.location,
        action = proposal.options.action,
        fromTab = configuration.name,
        tabs = MAIN_TAB_NAMES,
        baseUrl = BuildConfig.BASE_URL
    )
}

/** Bridge component "tab-links": only a name - the server then links a tab's start URL where a page means that tab */
class TabLinksCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "tab-links"
    }
}
