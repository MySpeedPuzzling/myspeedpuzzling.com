package com.myspeedpuzzling.app

import android.app.Activity
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.os.Build
import android.view.HapticFeedbackConstants
import android.view.LayoutInflater
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import com.google.android.material.bottomsheet.BottomSheetDialog
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.config.Hotwire
import dev.hotwire.navigation.destinations.HotwireDestination
import java.net.URI
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "link-menu" (docs/features/mobile-apps/native-chrome.md "Link menu", web:
 * native_link_menu_controller.js): a long press on a link to a page shows a Material 3 bottom sheet - the link's text
 * and address, then Open, Copy link, Share - instead of nothing. The page decides which links are navigations (it
 * sends `show` only for those, `_native-app.scss`); this checks the address: http(s) only, and for the app's own site
 * the path configuration's `link_menu: false` (NativePathConfiguration). Open replies to the page, which clicks the
 * link - the same visit as a tap. Copy link: the system clipboard (Android 13+ confirms it itself, older ones get a
 * toast). Share: the system share sheet (ShareComponent's). A link's own actions (`actions` [{title, url, icon}] - a
 * puzzle row's Add solving and Start solving) come after Open, checked by LinkMenuUrls.pageActions() and routed by the
 * navigator as any visit.
 */
class LinkMenuComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "show") return

        val data = try {
            JSONObject(message.jsonData)
        } catch (e: JSONException) {
            return
        }
        val url = data.optString("url")
        val title = data.optString("title").trim()
        val actions = LinkMenuUrls.pageActions(pageActionsOf(data.optJSONArray("actions")), BuildConfig.BASE_URL)
        val fragment = delegate.destination.fragment
        val activity = fragment.activity ?: return
        val offered = LinkMenuUrls.offersMenu(url, BuildConfig.BASE_URL) {
            Hotwire.config.pathConfiguration.properties(it)["link_menu"] == false
        }
        // One menu at a time
        if (!offered || shown?.isShowing == true) return

        // The long press landed: the system's own long-press tick, as a native list's context menu gives
        fragment.view?.performHapticFeedback(HapticFeedbackConstants.LONG_PRESS)
        show(activity, url, title, actions)
    }

    private fun pageActionsOf(array: JSONArray?): List<LinkMenuUrls.PageAction> {
        if (array == null) return emptyList()
        return (0 until array.length()).mapNotNull { index ->
            array.optJSONObject(index)?.let {
                LinkMenuUrls.PageAction(it.optString("title"), it.optString("url"), it.optString("icon"))
            }
        }
    }

    private fun show(activity: Activity, url: String, title: String, actions: List<LinkMenuUrls.PageAction>) {
        val shareable = LinkMenuUrls.shareable(url, BuildConfig.BASE_URL)
        val sheet = BottomSheetDialog(activity)
        val view = LayoutInflater.from(activity).inflate(R.layout.msp_link_menu, null)

        view.findViewById<TextView>(R.id.msp_link_menu_title).apply {
            text = title.ifEmpty { LinkMenuUrls.displayAddress(shareable) }
        }
        view.findViewById<TextView>(R.id.msp_link_menu_url).text = LinkMenuUrls.displayAddress(shareable)
        view.findViewById<TextView>(R.id.msp_link_menu_open).apply {
            if (!LinkMenuUrls.isOwnSite(url, BuildConfig.BASE_URL)) {
                setCompoundDrawablesRelativeWithIntrinsicBounds(R.drawable.ic_link_menu_open_external, 0, 0, 0)
            }
            setOnClickListener {
                sheet.dismiss()
                replyTo("show", """{"action":"open"}""")
            }
        }
        // The link's own actions under Open, in the page's order - a tap routes as a visit would
        val list = view as LinearLayout
        var at = list.indexOfChild(view.findViewById(R.id.msp_link_menu_open)) + 1
        actions.forEach { action ->
            val row = LayoutInflater.from(activity).inflate(R.layout.msp_link_menu_row, list, false) as TextView
            row.text = action.title
            row.setCompoundDrawablesRelativeWithIntrinsicBounds(iconOf(action.icon), 0, 0, 0)
            row.setOnClickListener {
                sheet.dismiss()
                delegate.destination.navigator.route(action.url)
            }
            list.addView(row, at++)
        }
        view.findViewById<TextView>(R.id.msp_link_menu_copy).setOnClickListener {
            sheet.dismiss()
            copy(activity, shareable, title)
        }
        view.findViewById<TextView>(R.id.msp_link_menu_share).setOnClickListener {
            sheet.dismiss()
            shareLink(activity, shareable, title.ifEmpty { null })
        }

        sheet.setContentView(view)
        sheet.show()
        shown = sheet
    }

    private var shown: BottomSheetDialog? = null

    /** The icons a page may name - anything else gets none (the shell draws only its own) */
    private fun iconOf(icon: String): Int = when (icon) {
        "add" -> R.drawable.ic_link_menu_add
        "stopwatch" -> R.drawable.ic_link_menu_stopwatch
        else -> 0
    }

    private fun copy(activity: Activity, link: String, title: String) {
        val clipboard = activity.getSystemService(Context.CLIPBOARD_SERVICE) as? ClipboardManager ?: return
        clipboard.setPrimaryClip(ClipData.newPlainText(title.ifEmpty { link }, link))
        // Android 13+ shows its own confirmation of every copy - a second one would be noise
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
            Toast.makeText(activity, R.string.link_menu_copied, Toast.LENGTH_SHORT).show()
        }
    }

    companion object {
        const val NAME = "link-menu"
    }
}

/** Pure decisions of the link menu (JVM-tested, LinkMenuUrlsTest; iOS LinkMenu.swift) */
object LinkMenuUrls {
    /** Query parameters of the app's own flow (where Back returns to), never part of an address worth sharing */
    val FLOW_QUERY_PARAMETERS = setOf("return", "return_title")

    /** At most this many of a link's own actions */
    const val MAX_PAGE_ACTIONS = 3
    private const val MAX_ACTION_TITLE = 60

    data class PageAction(val title: String, val url: String, val icon: String)

    /** A link's own actions as the page sent them: a title and an http(s) address of the app's own site, at most three */
    fun pageActions(actions: List<PageAction>, baseUrl: String): List<PageAction> = actions
        .map { it.copy(title = it.title.trim()) }
        .filter { action ->
            action.title.isNotEmpty() && action.title.length <= MAX_ACTION_TITLE &&
                parse(action.url)?.scheme?.lowercase() in setOf("http", "https") && isOwnSite(action.url, baseUrl)
        }
        .take(MAX_PAGE_ACTIONS)

    /** Whether a long-pressed link gets the menu: http(s) only; the site's own links where the path configuration allows */
    fun offersMenu(url: String, baseUrl: String, linkMenuOff: (String) -> Boolean): Boolean {
        val uri = parse(url) ?: return false
        if (uri.scheme?.lowercase() !in setOf("http", "https") || uri.host.isNullOrEmpty()) return false
        return if (isOwnSite(url, baseUrl)) !linkMenuOff(url) else true
    }

    fun isOwnSite(url: String, baseUrl: String): Boolean {
        val uri = parse(url) ?: return false
        val base = parse(baseUrl) ?: return false
        return uri.host?.lowercase() == base.host?.lowercase() && uri.port == base.port
    }

    /** The address Copy link and Share hand over: a link to the site without the app's flow parameters, any other as it is */
    fun shareable(url: String, baseUrl: String): String {
        if (!isOwnSite(url, baseUrl)) return url
        val queryStart = url.indexOf('?')
        if (queryStart < 0) return url
        val fragmentStart = url.indexOf('#', queryStart).let { if (it < 0) url.length else it }
        val kept = url.substring(queryStart + 1, fragmentStart)
            .split('&')
            .filter { it.isNotEmpty() && it.substringBefore('=') !in FLOW_QUERY_PARAMETERS }
        return url.substring(0, queryStart) +
            (if (kept.isEmpty()) "" else "?" + kept.joinToString("&")) +
            url.substring(fragmentStart)
    }

    /** The address as the sheet's second line shows it: no scheme, decoded where it can be (Japanese paths) */
    fun displayAddress(url: String): String {
        val shown = try {
            URI(url).let { uri -> (uri.host ?: "") + (if (uri.port > 0) ":${uri.port}" else "") + (uri.path ?: "") + (uri.query?.let { "?$it" } ?: "") }
        } catch (e: Exception) {
            null
        }
        return shown?.takeIf { it.isNotEmpty() } ?: url
    }

    private fun parse(url: String): URI? = try {
        URI(url)
    } catch (e: Exception) {
        null
    }
}
