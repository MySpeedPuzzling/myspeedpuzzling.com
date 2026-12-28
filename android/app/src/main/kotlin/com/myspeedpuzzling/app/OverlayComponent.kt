package com.myspeedpuzzling.app

import android.os.Handler
import android.os.Looper
import androidx.fragment.app.Fragment
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject
import java.util.Collections
import java.util.WeakHashMap

/**
 * Bridge component "overlay" (docs/features/mobile-apps/rc-fixes.md, web: native_overlay_controller.js): system Back
 * closes what the page has open over itself - the search bar, the Barcode reader, a web modal, a dropdown - before it
 * leaves the page or the app.
 *
 * The page reports `change {open}` whenever that changes. Only while something is open (and this page is the one in
 * front) is Back ours (HeldBack). Back then replies to the last `change`, and the page closes its topmost overlay and
 * answers at once.
 *
 * `window` = what is open is a window over the page, not a small list: in a sheet the page then scrolls it by itself
 * (MspWebBottomSheetFragment.windowOver). Already true while the window is still fading in.
 *
 * Never a dead Back: a new visit, a cold boot or an error screen on this page releases it (MspWebFragment), and a page
 * that does not answer within ANSWER_TIMEOUT_MS (replaced, still loading, never loaded) gets Back passed on as if
 * nothing were open.
 */
class OverlayComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private var answers = 0
    private val handler = Handler(Looper.getMainLooper())
    private val back = HeldBack(delegate.destination.fragment) { closeTopmost() }

    init {
        instances.add(this)
    }

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != EVENT_CHANGE) return

        answers++
        back.hold(OverlayBack.isOpen(message.jsonData))
        (delegate.destination.fragment as? MspWebBottomSheetFragment)?.windowOver(OverlayBack.isWindow(message.jsonData))
    }

    private fun closeTopmost() {
        val answersBefore = answers
        if (!replyTo(EVENT_CHANGE)) {
            back.passOn()
            return
        }
        // The page did not answer: Back does what it would have done with nothing open
        handler.postDelayed({
            if (OverlayBack.unanswered(answersBefore, answers, back.isEnabled)) back.passOn()
        }, ANSWER_TIMEOUT_MS)
    }

    override fun onStart() = back.onStart()

    override fun onStop() = back.onStop()

    companion object {
        const val NAME = "overlay"
        private const val EVENT_CHANGE = "change"

        /** How long Back waits for the page to answer before it is passed on */
        const val ANSWER_TIMEOUT_MS = 400L

        private val instances: MutableSet<OverlayComponent> = Collections.newSetFromMap(WeakHashMap())

        /** Something is open over this page: closes it and answers true (LeaveGuardComponent: first what is on top) */
        fun closesOver(fragment: Fragment): Boolean {
            val open = instances.firstOrNull { it.delegate.destination.fragment === fragment && it.back.isEnabled } ?: return false
            open.closeTopmost()
            return true
        }
    }
}

/** The decisions of OverlayComponent, without Android (OverlayBackTest) */
object OverlayBack {
    fun isOpen(jsonData: String): Boolean = flag(jsonData, "open")

    fun isWindow(jsonData: String): Boolean = flag(jsonData, "window")

    private fun flag(jsonData: String, name: String): Boolean = try {
        JSONObject(jsonData).optBoolean(name, false)
    } catch (e: JSONException) {
        false
    }

    /** Back was not answered by the page (no `change` since it was sent) while still held: pass it on */
    fun unanswered(answersBefore: Int, answersNow: Int, stillHeld: Boolean): Boolean = stillHeld && answersNow == answersBefore
}

/**
 * Only a name (`sheet-windows`): a window of the page works inside a sheet too - its text scrolls, a pull leaves the sheet
 * alone, system Back closes the window and not the sheet. The site gives sheets of an older build no such window
 */
class SheetWindowsCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "sheet-windows"
    }
}
