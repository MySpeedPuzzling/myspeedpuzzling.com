package com.myspeedpuzzling.app

import android.view.View
import android.os.Handler
import android.os.Looper
import androidx.activity.OnBackPressedCallback
import androidx.fragment.app.Fragment
import androidx.lifecycle.LifecycleOwner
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
 * front) does our Back callback exist for the system: Hotwire's own callback and the system's back-to-home stay in
 * charge otherwise, so predictive back (Android 13+) keeps its animations. Back then replies to the last `change`, and
 * the page closes its topmost overlay and answers at once.
 *
 * Never a dead Back: a new visit, a cold boot or an error screen on this page releases it (MspWebFragment), and a page
 * that does not answer within ANSWER_TIMEOUT_MS (replaced, still loading, never loaded) gets Back passed on as if
 * nothing were open.
 */
class OverlayComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private var open = false
    private var started = true
    private var registeredFor: LifecycleOwner? = null
    private var answers = 0
    private val handler = Handler(Looper.getMainLooper())

    private val callback = object : OnBackPressedCallback(false) {
        override fun handleOnBackPressed() {
            val answersBefore = answers
            if (!replyTo(EVENT_CHANGE)) {
                passBackOn()
                return
            }
            handler.postDelayed({
                if (OverlayBack.unanswered(answersBefore, answers, isEnabled)) passBackOn()
            }, ANSWER_TIMEOUT_MS)
        }
    }

    init {
        instances.add(this)
    }

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != EVENT_CHANGE) return

        answers++
        open = OverlayBack.isOpen(message.jsonData)
        register()
        refresh()
    }

    /** The page is gone or going (a new visit, an error screen): nothing of it is open any more */
    fun release() {
        open = false
        refresh()
    }

    /** The page did not answer: Back does what it would have done with nothing open */
    private fun passBackOn() {
        release()
        delegate.destination.fragment.activity?.onBackPressedDispatcher?.onBackPressed()
    }

    /**
     * Coming back to the app, the page's view starts before the activity does, so Hotwire's callback (added again by the
     * activity's start) would be asked first and Back would leave the page under an open window. Ours is added again once
     * the whole start is done.
     */
    override fun onStart() {
        started = true
        refresh()
        handler.post {
            if (!started || registeredFor == null) return@post
            registeredFor = null
            register()
        }
    }

    override fun onStop() {
        started = false
        refresh()
    }

    /** After the callback of Hotwire's activity delegate: the last one added is asked first; gone with the page's view */
    private fun register() {
        val fragment = delegate.destination.fragment
        val owner = fragment.viewLifecycleOwnerLiveData.value ?: return
        if (registeredFor === owner) return

        callback.remove()
        fragment.activity?.onBackPressedDispatcher?.addCallback(owner, callback) ?: return
        registeredFor = owner
    }

    private fun refresh() {
        callback.isEnabled = OverlayBack.handlesBack(
            open = open,
            started = started,
            shown = delegate.destination.fragment.view?.let(::visibleInTree) == true
        )
    }

    /**
     * The page's tab is the one shown - its navigator host is not hidden. Only up to the activity's content: the window's
     * decor stays invisible until the activity resumes, so View.isShown is still false in onStart (back from the
     * settings the callback stayed off and Back left the app)
     */
    private fun visibleInTree(view: View): Boolean {
        var current: View? = view
        while (current != null && current.id != android.R.id.content) {
            if (current.visibility != View.VISIBLE) return false
            current = current.parent as? View
        }
        return true
    }

    companion object {
        const val NAME = "overlay"
        private const val EVENT_CHANGE = "change"

        /** How long Back waits for the page to answer before it is passed on */
        const val ANSWER_TIMEOUT_MS = 400L

        private val instances: MutableSet<OverlayComponent> = Collections.newSetFromMap(WeakHashMap())

        /** A new visit, cold boot or error screen of this page (MspWebFragment) */
        fun releaseFor(fragment: Fragment) {
            instances.toList().filter { it.delegate.destination.fragment === fragment }.forEach { it.release() }
        }

        /** A tab switch only hides the other tabs' views (HotwireBottomNavigationController): MainActivity calls this */
        fun refreshAll() {
            instances.toList().forEach { it.refresh() }
        }
    }
}

/** The decisions of OverlayComponent, without Android (OverlayBackTest) */
object OverlayBack {
    fun isOpen(jsonData: String): Boolean = try {
        JSONObject(jsonData).optBoolean("open", false)
    } catch (e: JSONException) {
        false
    }

    /** Back was not answered by the page (no `change` since it was sent) while still held: pass it on */
    fun unanswered(answersBefore: Int, answersNow: Int, stillHeld: Boolean): Boolean = stillHeld && answersNow == answersBefore

    /** Back is ours only for an open overlay on the page the player sees */
    fun handlesBack(open: Boolean, started: Boolean, shown: Boolean): Boolean = open && started && shown
}
