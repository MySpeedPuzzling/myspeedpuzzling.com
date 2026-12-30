package com.myspeedpuzzling.app

import android.text.TextUtils
import android.view.Gravity
import android.view.View
import android.widget.TextView
import androidx.appcompat.widget.Toolbar
import androidx.core.widget.TextViewCompat
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "page-name" (docs/features/mobile-apps/native-chrome.md "The page's name in the bar"): on an inner page the
 * bar shows the page's name once its heading has gone under the bar, and takes it away when the heading is back. The page
 * sends the whole state each time - `state` {name, gone} - after every load and at every change; it hears nothing back.
 */
class PageNameComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "state") return
        val screen = delegate.destination as? MspWebFragment ?: return
        screen.pageName.said(PageName.parse(message.jsonData), message.metadata?.url, screen.toolbarForNavigation())
    }

    companion object {
        const val NAME = "page-name"
    }
}

/** The name one screen's bar shows now; the decisions are JVM-tested (PageNameTest) */
class PageName {
    private var name: String? = null
    private var page: String? = null

    /** [page]: the address of the page that says it */
    fun said(name: String?, page: String?, toolbar: Toolbar?) {
        this.page = page
        if (this.name == name) return
        this.name = name
        toolbar?.let { PageNameLabel.show(it, name, animated = true) }
    }

    /**
     * A page is on the screen: the name of another one before it goes. A page without a name sends nothing at all; one that has
     * one may have sent it before this
     */
    fun rendered(location: String, toolbar: Toolbar?) {
        if (name == null || samePage(page, location)) return
        name = null
        toolbar?.let { PageNameLabel.show(it, null, animated = false) }
    }

    /** The bar is new (Back to this screen) or got its buttons: the name stands after them, at once */
    fun place(toolbar: Toolbar) = PageNameLabel.place(toolbar, name)

    companion object {
        fun parse(jsonData: String): String? = try {
            val state = JSONObject(jsonData)
            NavButtons.text(state, "name")?.trim()?.takeIf { it.isNotEmpty() && state.optBoolean("gone") }
        } catch (e: JSONException) {
            null
        }

        /** The same page, whatever its anchor */
        fun samePage(one: String?, other: String?): Boolean =
            one != null && other != null && one.substringBefore('#') == other.substringBefore('#')
    }
}

/**
 * The label itself, after Back and before the actions. TalkBack does not read it: the page has its heading, and the screen
 * its pane title
 */
object PageNameLabel {
    private const val TAG = "msp-page-name"
    private const val FADE_MS = 180L

    fun show(toolbar: Toolbar, name: String?, animated: Boolean) {
        val label = toolbar.findViewWithTag<TextView>(TAG) ?: if (name == null) return else add(toolbar)
        if (name != null) label.text = name
        label.animate().cancel()
        val alpha = if (name == null) 0f else 1f
        if (animated) label.animate().alpha(alpha).setDuration(FADE_MS).start() else label.alpha = alpha
    }

    fun place(toolbar: Toolbar, name: String?) {
        toolbar.findViewWithTag<View>(TAG)?.let { toolbar.removeView(it) }
        if (name != null) show(toolbar, name, animated = false)
    }

    private fun add(toolbar: Toolbar): TextView {
        val density = toolbar.resources.displayMetrics.density
        return TextView(Palette.host(toolbar.context)).apply {
            tag = TAG
            TextViewCompat.setTextAppearance(this, com.google.android.material.R.style.TextAppearance_Material3_TitleLarge)
            setTextColor(Palette.color(toolbar.context, com.google.android.material.R.attr.colorOnSurface))
            isSingleLine = true
            ellipsize = TextUtils.TruncateAt.END
            gravity = Gravity.START or Gravity.CENTER_VERTICAL
            importantForAccessibility = View.IMPORTANT_FOR_ACCESSIBILITY_NO
            alpha = 0f
            toolbar.addView(this, Toolbar.LayoutParams(Toolbar.LayoutParams.MATCH_PARENT, Toolbar.LayoutParams.WRAP_CONTENT).apply {
                gravity = Gravity.START or Gravity.CENTER_VERTICAL
                marginStart = (8 * density).toInt()
                marginEnd = (8 * density).toInt()
            })
        }
    }
}
