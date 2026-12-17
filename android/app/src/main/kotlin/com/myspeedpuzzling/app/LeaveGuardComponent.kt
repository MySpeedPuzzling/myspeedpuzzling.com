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
    private val back = HeldBack(destination.fragment) { askUnlessOverlaid() }

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        when (message.event) {
            EVENT_CHANGE -> {
                // The page is there and speaks: a question still waiting belongs to a page that went away
                state.answered()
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
            if (back.held) askUnlessOverlaid() else destination.navigator.pop()
        }
    }

    /** What is open over the page closes first, as with nothing typed */
    private fun askUnlessOverlaid() {
        if (!OverlayComponent.closesOver(destination.fragment)) ask()
    }

    private fun ask() {
        val question = state.ask() ?: return
        if (!replyTo(EVENT_CHANGE)) {
            leave()
            return
        }
        // Cleared in any case (a reload or error screen meanwhile): a question left waiting would swallow every later Back
        handler.postDelayed({ if (state.giveUp(question) && back.held) leave() }, LeaveGuard.PATIENCE_MS)
    }

    private fun leave() {
        state.answered()
        // Gone meanwhile, or another page stands over it: the text stays guarded
        if (destination.navigator.currentDestination !== destination) return
        back.hold(false)
        destination.navigator.pop()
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

    /** The patience ran out: the question no longer waits; true = it was still waiting */
    fun giveUp(question: Int): Boolean {
        if (waiting != question) return false
        waiting = null
        return true
    }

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
