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
            "connect" -> answer(activity, "connect", cards.allowed(), always = true)
            "tap" -> {
                activity.liveCardPage = WeakReference(this)
                answer(activity, "tap", cards.allowed(), always = false)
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
    fun offerTap(activity: MainActivity): Boolean =
        delegate.destination.fragment.isAdded && answer(activity, "tap", LiveCards.of(activity).allowed(), always = false)

    /** Whether the tap was handed out; one the page did not get (no page behind the bridge any more) keeps waiting */
    private fun answer(activity: MainActivity, event: String, allowed: Boolean, always: Boolean): Boolean {
        val navigator = delegate.destination.navigator
        val tap = if (activity.isFrontNavigator(navigator)) {
            LiveCardTaps.shared.waitingFor(receivedMessageFor(event)?.metadata?.url, navigator.configuration.name)
        } else {
            null
        }
        if (tap == null && !always) return false
        if (!replyTo(event, LiveCardTaps.answer(allowed, tap)) || tap == null) return false
        LiveCardTaps.shared.given(tap)
        return true
    }

    companion object {
        const val NAME = "live-card"
    }
}
