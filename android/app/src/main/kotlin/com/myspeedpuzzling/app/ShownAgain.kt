package com.myspeedpuzzling.app

import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination

/**
 * "Your tab is shown again" for the page (docs/features/mobile-apps/native-chrome.md "Fresh when shown again", Jan's
 * F17). Each tab keeps its own WebView and Hotwire only hides the tab's container, which the WebView does not see: every
 * tab's page stays `visible` to itself, a tab switch fires no `visibilitychange`, and all four turn visible together when
 * the app comes back. So the shell says it: on a tab selected and on the app back in front, the page of the tab in front
 * gets [EVENT] (native_page_refresh.js brings a page fetched more than a few seconds ago up to date in the background).
 * The WebViews are never paused (a paused WebView commits no frame: a hidden preload would never report its render).
 */
object ShownAgain {
    const val EVENT = "msp:shown-again"

    const val SCRIPT = "document.dispatchEvent(new Event('$EVENT'))"
}

/**
 * Bridge component "shown-again": only a name - the page listens for [ShownAgain.EVENT] instead of `visibilitychange`
 * when the shell advertises it (older shells: the visibility the WebViews report)
 */
class ShownAgainCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "shown-again"
    }
}
