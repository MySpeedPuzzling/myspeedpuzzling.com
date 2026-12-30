package com.myspeedpuzzling.app

import android.os.Handler
import android.os.Looper
import android.view.View
import androidx.activity.ComponentDialog
import androidx.activity.OnBackPressedCallback
import androidx.activity.OnBackPressedDispatcher
import androidx.fragment.app.DialogFragment
import androidx.fragment.app.Fragment
import androidx.lifecycle.LifecycleOwner
import java.util.Collections
import java.util.WeakHashMap

/**
 * System Back held for one page (OverlayComponent: something is open over it; LeaveGuardComponent: something typed is not
 * saved). Only while [held] and this page is the one in front does the callback exist for the system: Hotwire's own
 * callback and the system's back-to-home stay in charge otherwise, so predictive back (Android 13+) keeps its animations.
 * A sheet is a window of its own: the system asks its dialog, never the activity below it - so there Back is held there.
 */
class HeldBack(private val fragment: Fragment, private val onBack: () -> Unit) {
    var held = false
        private set

    val isEnabled get() = callback.isEnabled

    private var started = true
    private var registeredFor: LifecycleOwner? = null
    private val handler = Handler(Looper.getMainLooper())

    private val callback = object : OnBackPressedCallback(false) {
        override fun handleOnBackPressed() = onBack()
    }

    init {
        instances.add(this)
    }

    fun hold(hold: Boolean) {
        held = hold
        if (hold) register()
        refresh()
    }

    /** Back does what it would have done with nothing held */
    fun passOn() {
        hold(false)
        dispatcher()?.onBackPressed()
    }

    /**
     * Coming back to the app, the page's view starts before the activity does, so Hotwire's callback (added again by the
     * activity's start) would be asked first and Back would leave the page under an open window. Ours is added again once
     * the whole start is done.
     */
    fun onStart() {
        started = true
        refresh()
        handler.post {
            if (!started || registeredFor == null) return@post
            registeredFor = null
            register()
        }
    }

    fun onStop() {
        started = false
        refresh()
    }

    /** After the callback of Hotwire's activity delegate: the last one added is asked first; gone with the page's view */
    private fun register() {
        val owner = fragment.viewLifecycleOwnerLiveData.value ?: return
        if (registeredFor === owner) return

        callback.remove()
        dispatcher()?.addCallback(owner, callback) ?: return
        registeredFor = owner
    }

    private fun dispatcher(): OnBackPressedDispatcher? =
        ((fragment as? DialogFragment)?.dialog as? ComponentDialog)?.onBackPressedDispatcher
            ?: fragment.activity?.onBackPressedDispatcher

    private fun refresh() {
        callback.isEnabled = handlesBack(held = held, started = started, shown = fragment.view?.let(::visibleInTree) == true)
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
        private val instances: MutableSet<HeldBack> = Collections.newSetFromMap(WeakHashMap())

        /** A tab switch only hides the other tabs' views (HotwireBottomNavigationController): MainActivity calls this */
        fun refreshAll() {
            instances.toList().forEach { it.refresh() }
        }

        /** A new visit, cold boot or error screen of this page (MspWebFragment): nothing of the old one is held any more */
        fun releaseFor(fragment: Fragment) {
            instances.toList().filter { it.fragment === fragment }.forEach { it.hold(false) }
        }

        /** Back is ours only for something held on the page the player sees */
        fun handlesBack(held: Boolean, started: Boolean, shown: Boolean): Boolean = held && started && shown
    }
}
