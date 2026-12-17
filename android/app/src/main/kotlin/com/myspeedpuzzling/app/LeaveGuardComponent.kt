package com.myspeedpuzzling.app

import android.os.Handler
import android.os.Looper
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "leave-guard" (docs/features/mobile-apps/native-chrome.md "Back over unsaved text", web:
 * native_leave_guard_controller.js, iOS twin LeaveGuardComponent.swift): Back asks before typed text is lost.
 *
 * The page reports `change {held}`. Only while it is held, system Back (HeldBack) and the toolbar's ← ask the page instead
 * of leaving: the reply to `change` makes it say `asked` at once and open its own "Leave without saving?", and `leave`
 * comes when the player chose to. What is open over the page goes first, as without unsaved text (OverlayComponent).
 *
 * Never a dead Back: a page that does not answer in time is left as if nothing were held.
 */
class LeaveGuardComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private val destination get() = delegate.destination
    private val handler = Handler(Looper.getMainLooper())
    private val state = LeaveGuard()
    private val back = HeldBack(destination.fragment) {
        if (!OverlayComponent.closesOver(destination.fragment)) ask()
    }

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        when (message.event) {
            EVENT_CHANGE -> {
                back.hold(LeaveGuard.isHeld(message.jsonData))
                if (back.held) takeArrow()
            }
            EVENT_ASKED -> state.answered()
            EVENT_LEAVE -> leave()
        }
    }

    /** Hotwire's ← pops at once, past system Back. Set once, it asks only while something is held */
    private fun takeArrow() {
        // A tab's first screen has no ← (NavButtonComponent has the slot)
        if (destination.navigator.isAtStartDestination()) return
        destination.toolbarForNavigation()?.setNavigationOnClickListener {
            if (back.held) ask() else destination.navigator.pop()
        }
    }

    private fun ask() {
        val question = state.ask() ?: return
        if (!replyTo(EVENT_CHANGE)) {
            leave()
            return
        }
        handler.postDelayed({ if (back.held && state.isUnanswered(question)) leave() }, LeaveGuard.PATIENCE_MS)
    }

    private fun leave() {
        state.answered()
        back.hold(false)
        // Gone meanwhile, or another page stands over it
        if (destination.navigator.currentDestination === destination) destination.navigator.pop()
    }

    override fun onStart() = back.onStart()

    override fun onStop() = back.onStop()

    companion object {
        const val NAME = "leave-guard"
        private const val EVENT_CHANGE = "change"
        private const val EVENT_ASKED = "asked"
        private const val EVENT_LEAVE = "leave"
    }
}

/** The decisions of LeaveGuardComponent, without Android (LeaveGuardTest; iOS: LeaveGuardState) */
class LeaveGuard {
    private var questions = 0
    private var waiting: Int? = null

    /** Back was used: the number of the question to send, null while one waits for its answer */
    fun ask(): Int? {
        if (waiting != null) return null
        questions++
        waiting = questions
        return questions
    }

    fun answered() {
        waiting = null
    }

    fun isUnanswered(question: Int): Boolean = waiting == question

    companion object {
        /** How long Back waits for the page to say that it asks. Longer than a busy page needs: giving up loses the text */
        const val PATIENCE_MS = 1000L

        fun isHeld(jsonData: String): Boolean = try {
            JSONObject(jsonData).optBoolean("held", false)
        } catch (e: JSONException) {
            false
        }
    }
}
