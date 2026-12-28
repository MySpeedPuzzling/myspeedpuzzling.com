package com.myspeedpuzzling.app

import android.util.TypedValue
import android.view.Gravity
import android.view.View
import android.widget.ImageButton
import android.widget.ImageView
import androidx.appcompat.widget.Toolbar
import androidx.appcompat.widget.TooltipCompat
import androidx.core.content.ContextCompat

/**
 * The left of a drawer shell's top bar (`nav-drawer`, Jan 2026-12-11, native-chrome.md "Navigation drawer"): ☰ is
 * always on the left, the side the drawer comes from.
 *
 * - a tab's first screen: ☰ is the toolbar's navigation icon, the logo (to Home) right after it;
 * - a pushed screen: Hotwire's ← Back stays the navigation icon and ☰ sits right after it.
 *
 * Material's toolbar has one navigation slot, so the second leading button is a view of ours at the start of the
 * toolbar's content area, 48 dp square at least - nothing near the screen edge that would fight gesture Back. Used by
 * NavButtonComponent (the page's bar) and NavBarPrefill (the tab's last bar until the page connects); both may apply it
 * to the same toolbar, the last one wins and an equal view is kept (no redraw). Main thread only.
 */
object LeadingBar {
    /** The view after the navigation icon, found by this tag */
    private const val TAG = "msp-leading-after"

    /**
     * Shows [leading] on [toolbar]; [onTap] answers a tap on any of its buttons. A ☰ in [NavButtons.Leading.navigation]
     * takes the navigation icon (a tab's first screen); otherwise Hotwire's Back keeps it - never touched here.
     */
    fun apply(toolbar: Toolbar, leading: NavButtons.Leading, onTap: (NavButtons.Button) -> Unit) {
        leading.navigation?.let { drawer ->
            toolbar.navigationIcon = ContextCompat.getDrawable(Palette.host(toolbar.context), R.drawable.ic_nav_menu)
            toolbar.navigationContentDescription = drawer.title
            toolbar.setNavigationOnClickListener { onTap(drawer) }
        }

        val after = leading.after ?: return clear(toolbar)
        val existing = toolbar.findViewWithTag<ImageButton>(TAG)
        val view = existing?.takeIf { it.getTag(R.id.msp_leading_kind) == after.style } ?: run {
            existing?.let { toolbar.removeView(it) }
            create(toolbar, after).also { button ->
                toolbar.addView(button, Toolbar.LayoutParams(Toolbar.LayoutParams.WRAP_CONTENT, dp(toolbar, 48)).apply {
                    gravity = Gravity.START or Gravity.CENTER_VERTICAL
                })
            }
        }
        view.contentDescription = after.title
        TooltipCompat.setTooltipText(view, after.title)
        view.setOnClickListener { onTap(after) }

        // Right after the navigation button (56 dp wide), not after Material's 72 dp keyline: two 48 dp targets side by
        // side. The toolbar's own inset comes back with clear()
        if (toolbar.getTag(R.id.msp_leading_inset) == null) {
            toolbar.setTag(R.id.msp_leading_inset, toolbar.contentInsetStartWithNavigation)
        }
        toolbar.contentInsetStartWithNavigation = 0
    }

    /** No leading ☰ on this page (an older layout, an error screen): the view after the navigation icon goes */
    fun clear(toolbar: Toolbar) {
        toolbar.findViewWithTag<View>(TAG)?.let { toolbar.removeView(it) }
        (toolbar.getTag(R.id.msp_leading_inset) as? Int)?.let { inset ->
            toolbar.contentInsetStartWithNavigation = inset
            toolbar.setTag(R.id.msp_leading_inset, null)
        }
    }

    private fun create(toolbar: Toolbar, button: NavButtons.Button): ImageButton {
        val context = Palette.host(toolbar.context)
        val logo = button.style == "logo"
        return ImageButton(context).apply {
            tag = TAG
            setTag(R.id.msp_leading_kind, button.style)
            setImageDrawable(if (logo) Palette.barLogo(context) else ContextCompat.getDrawable(context, R.drawable.ic_nav_menu))
            scaleType = ImageView.ScaleType.CENTER
            minimumWidth = dp(toolbar, 48)
            minimumHeight = dp(toolbar, 48)
            // The logo gets a little air on both sides; the ☰ is centred in its 48 dp square
            val padding = if (logo) dp(toolbar, 8) else 0
            setPadding(padding, 0, padding, 0)
            // The toolbar actions' own press feedback: a borderless ripple
            val value = TypedValue()
            context.theme.resolveAttribute(androidx.appcompat.R.attr.actionBarItemBackground, value, true)
            if (value.resourceId != 0) background = ContextCompat.getDrawable(context, value.resourceId)
        }
    }

    private fun dp(view: View, value: Int): Int = (value * view.resources.displayMetrics.density).toInt()
}
