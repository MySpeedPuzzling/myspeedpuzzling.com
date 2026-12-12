package com.myspeedpuzzling.app

import android.view.View
import androidx.annotation.OptIn
import androidx.appcompat.widget.Toolbar
import androidx.core.content.ContextCompat
import com.google.android.material.badge.BadgeDrawable
import com.google.android.material.badge.BadgeUtils
import com.google.android.material.badge.ExperimentalBadgeUtils
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import java.util.WeakHashMap

/**
 * Unread count badges on the top bar's Messages and Notifications (docs/features/mobile-apps/native-chrome.md "Top
 * bar", Jan 2026-12-03: a new message showed no mark). Advertising this name makes the server send those buttons with
 * plain icons, a `badge` count and a `badgeLabel` (`%count%` filled in here); NavButtonComponent draws them with
 * Material's BadgeDrawable and takes live updates as `badges` (a new or read message by Mercure, the foreground
 * refresh). Handles no message itself.
 */
class NavBadgesCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "nav-badges"
    }
}

/**
 * The counts the pages last reported, shared by every tab's toolbar: a message read on one tab clears the badge on the
 * others without a reload. Main thread only (bridge messages arrive there).
 */
object NavBadgeStore {
    private val counts = mutableMapOf<String, Int>()
    private val bars = WeakHashMap<NavButtonComponent, Unit>()

    fun count(id: String): Int = counts[id] ?: 0

    fun observe(bar: NavButtonComponent) {
        bars[bar] = Unit
    }

    fun update(new: Map<String, Int>) {
        if (!NavButtons.countsChange(counts, new)) return
        counts.putAll(new)
        bars.keys.toList().forEach { it.showBadges() }
    }
}

/**
 * A Material badge on a toolbar action: brand coral, bold white number (2.8:1 - Jan's pick, native-chrome.md "Top bar").
 * Attached to the action's own view only once that view exists, and every attach / detach runs in order on the
 * toolbar's queue - a page reconnecting (new actions) never leaves a badge on an old or reused view. Attached to the
 * view (not by Material's toolbar helper), so the action keeps its own description: the label NavButtonComponent sets.
 *
 * The helper also moves the badge in by Material's toolbar offset (`BadgeUtils.setToolbarOffset`, 12 dp each way: from
 * the 48 dp action's corner to the 24 dp icon's). Without it the badge sat on the action's corner, so the bell's - the
 * last action, flush with the screen's right edge - was cut in half there (device walk 2026-12-12). The same amounts go
 * on through the public offsets ([NavButtons.toolbarBadgeOffset]), and the badge is kept inside the toolbar besides.
 */
@OptIn(markerClass = [ExperimentalBadgeUtils::class])
class ToolbarBadge(private val toolbar: Toolbar) {
    private val drawable = BadgeDrawable.create(toolbar.context).apply {
        setTextAppearance(R.style.MspBadgeText)
        backgroundColor = ContextCompat.getColor(toolbar.context, R.color.msp_badge)
        badgeTextColor = 0xFFFFFFFF.toInt()
        val extra = toolbar.resources.getDimensionPixelOffset(R.dimen.msp_badge_toolbar_offset)
        horizontalOffsetWithText = NavButtons.toolbarBadgeOffset(horizontalOffsetWithText, extra)
        verticalOffsetWithText = NavButtons.toolbarBadgeOffset(verticalOffsetWithText, extra)
        horizontalOffsetWithoutText = NavButtons.toolbarBadgeOffset(horizontalOffsetWithoutText, extra)
        verticalOffsetWithoutText = NavButtons.toolbarBadgeOffset(verticalOffsetWithoutText, extra)
        // A last resort on a narrow bar: never past the toolbar's edges (the action's grandparent)
        setAutoAdjustToWithinGrandparentBounds(true)
        isVisible = false
    }
    private var anchor: View? = null
    private var released = false
    private var label: String? = null

    /**
     * The toolbar laid out again: the badge follows its action. A tab that started over in the background (a sign-in on
     * another tab, AuthStateComponent) builds its actions while it is hidden: the badge was placed on a view without a
     * size (Material reads the anchor's bounds once, when attached) or on one the toolbar replaced, and Home showed
     * Messages without its count until the count changed (release QA 2026-12-04, native-chrome.md "QA fixes"). Showing
     * the tab lays the toolbar out: the badge is placed again.
     */
    private val relayout = View.OnLayoutChangeListener { _, _, _, _, _, _, _, _, _ ->
        val current = label
        if (released || !drawable.isVisible || current == null) return@OnLayoutChangeListener
        toolbar.post {
            if (released || !drawable.isVisible) return@post
            val view = NavButtons.actionView(toolbar, current) ?: return@post
            if (view === anchor) {
                BadgeUtils.setBadgeDrawableBounds(drawable, view, null)
            } else {
                detachFromAnchor()
                BadgeUtils.attachBadgeDrawable(drawable, view)
                anchor = view
            }
        }
    }

    init {
        toolbar.addOnLayoutChangeListener(relayout)
    }

    /** [text] null = no badge; [label] = the action's current description, which finds its view */
    fun show(text: String?, label: String) {
        if (text == null) {
            drawable.isVisible = false
            drawable.clearText()
            toolbar.post { if (!released) detachFromAnchor() }
            return
        }
        drawable.text = text
        drawable.isVisible = true
        this.label = label
        attachWhenLaidOut(label, attempts = 3)
    }

    private fun attachWhenLaidOut(label: String, attempts: Int) {
        toolbar.post {
            if (released || !drawable.isVisible) return@post
            val view = NavButtons.actionView(toolbar, label)
            when {
                view == null -> if (attempts > 1) attachWhenLaidOut(label, attempts - 1)
                view !== anchor -> {
                    detachFromAnchor()
                    BadgeUtils.attachBadgeDrawable(drawable, view)
                    anchor = view
                }
            }
        }
    }

    private fun detachFromAnchor() {
        anchor?.let { BadgeUtils.detachBadgeDrawable(drawable, it) }
        anchor = null
    }

    /** Before the actions are rebuilt: off its view at once, and nothing queued attaches it again */
    fun release() {
        released = true
        toolbar.removeOnLayoutChangeListener(relayout)
        detachFromAnchor()
    }
}
