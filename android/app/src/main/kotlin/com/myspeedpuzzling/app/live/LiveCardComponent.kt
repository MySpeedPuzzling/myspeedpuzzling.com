package com.myspeedpuzzling.app.live

import com.myspeedpuzzling.app.MainActivity
import com.myspeedpuzzling.app.ShellTrail
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject
import java.lang.ref.WeakReference

/**
 * Bridge component "live-card" (docs/features/mobile-apps/lock-screen.md "The bridge component"): the page shows, changes and
 * ends the card and asks for a tap of the tile or the card. `secret` and `token` are the iPhone's: no answer. A page the app
 * loaded in a hidden tab by itself changes nothing (as for auth-state), and only the page in front is given a tap.
 */
class LiveCardComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        val activity = delegate.destination.fragment.activity as? MainActivity ?: return
        val cards = LiveCards.of(activity)

        when (message.event) {
            "connect" -> {
                val tap = waiting(activity, "connect")
                if (replyTo("connect", LiveCardTaps.answer(cards.allowed(), tap)) && tap != null) LiveCardTaps.shared.given(tap)
            }
            "tap" -> {
                activity.liveCardPage = WeakReference(this)
                giveTap(activity)
            }
            "show", "end" -> {
                if (!activity.reportCounts(delegate.destination.navigator)) return
                val data = try {
                    JSONObject(message.jsonData)
                } catch (e: JSONException) {
                    return
                }
                if (message.event == "end") {
                    (data.opt("id") as? String)?.let { cards.end(it) }
                } else {
                    data.optJSONObject("card")?.let(LiveCard::of)?.let { cards.show(it, tapped = data.optBoolean("tapped")) }
                }
            }
        }
    }

    /** A tap that came while this page is open; true = the page has it */
    fun offerTap(activity: MainActivity): Boolean = delegate.destination.fragment.isAdded && giveTap(activity)

    /** One the page did not get (no page behind the bridge any more) keeps waiting */
    private fun giveTap(activity: MainActivity): Boolean {
        val tap = waiting(activity, "tap") ?: return false
        if (!replyTo("tap", LiveCardTaps.answer(tap))) return false
        LiveCardTaps.shared.given(tap)
        return true
    }

    private fun waiting(activity: MainActivity, event: String): LiveCardTaps.Tap? {
        val navigator = delegate.destination.navigator
        if (!activity.isFrontNavigator(navigator)) return null
        return LiveCardTaps.shared.waitingFor(receivedMessageFor(event)?.metadata?.url, navigator.configuration.name)
    }

    companion object {
        const val NAME = "live-card"
    }
}
