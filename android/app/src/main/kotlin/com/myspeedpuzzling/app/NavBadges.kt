package com.myspeedpuzzling.app

import androidx.annotation.OptIn
import androidx.appcompat.widget.ActionMenuView
import androidx.appcompat.widget.Toolbar
import androidx.core.content.ContextCompat
import androidx.core.view.ViewCompat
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

/** A Material badge on a toolbar action: white text on the darker coral (5.7:1, AA for its small text) */
@OptIn(markerClass = [ExperimentalBadgeUtils::class])
class ToolbarBadge(private val toolbar: Toolbar, private val itemId: Int) {
    private val drawable = BadgeDrawable.create(toolbar.context).apply {
        backgroundColor = ContextCompat.getColor(toolbar.context, R.color.msp_badge)
        badgeTextColor = 0xFFFFFFFF.toInt()
        isVisible = false
    }
    private var attached = false

    /**
     * [label] = what TalkBack says for the action while the badge shows (Material's badge replaces the action's own
     * description with its own). No badge: detached, so the action's title speaks again.
     */
    fun show(text: String?, label: String) {
        if (text == null) {
            drawable.clearText()
            detach()
            // Material's detach leaves a delegate that speaks no description at all (also on an action view the
            // toolbar reuses after a rebuild): give the action its title back
            toolbar.post { speakTitle(label) }
            return
        }
        drawable.text = text
        drawable.setContentDescriptionForText(label)
        drawable.isVisible = true
        if (!attached) {
            // Finds the action's view once the toolbar has laid it out
            BadgeUtils.attachBadgeDrawable(drawable, toolbar, itemId)
            attached = true
        }
    }

    /** The action whose own description is [label] (its title) loses the delegate BadgeUtils left on it */
    private fun speakTitle(label: String) {
        val menuView = (0 until toolbar.childCount).map { toolbar.getChildAt(it) }.firstOrNull { it is ActionMenuView } as? ActionMenuView ?: return
        (0 until menuView.childCount).map { menuView.getChildAt(it) }
            .filter { it.contentDescription?.toString() == label }
            .forEach { ViewCompat.setAccessibilityDelegate(it, null) }
    }

    /** Before the action is removed: the badge sits on its view's overlay, which the toolbar may reuse */
    fun detach() {
        if (attached) {
            BadgeUtils.detachBadgeDrawable(drawable, toolbar, itemId)
            attached = false
        }
    }
}
