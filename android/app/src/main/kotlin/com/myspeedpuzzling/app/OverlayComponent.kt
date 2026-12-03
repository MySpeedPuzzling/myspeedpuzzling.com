package com.myspeedpuzzling.app

import android.view.View
import androidx.activity.OnBackPressedCallback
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
 * the page closes its topmost overlay and reports again.
 */
class OverlayComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private var open = false
    private var started = true
    private var registeredFor: LifecycleOwner? = null

    private val callback = object : OnBackPressedCallback(false) {
        override fun handleOnBackPressed() {
            replyTo(EVENT_CHANGE)
        }
    }

    init {
        instances.add(this)
    }

    override fun onReceive(message: Message) {
        if (message.event != EVENT_CHANGE) return

        open = OverlayBack.isOpen(message.jsonData)
        register()
        refresh()
    }

    override fun onStart() {
        started = true
        refresh()
    }

    override fun onStop() {
        started = false
        refresh()
    }

    /** After the callback of Hotwire's activity delegate, so ours goes first; gone with the page's view */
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

        private val instances: MutableSet<OverlayComponent> = Collections.newSetFromMap(WeakHashMap())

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

    /** Back is ours only for an open overlay on the page the player sees */
    fun handlesBack(open: Boolean, started: Boolean, shown: Boolean): Boolean = open && started && shown
}
