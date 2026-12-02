package com.myspeedpuzzling.app

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Canvas
import android.graphics.Paint
import android.graphics.Typeface
import android.graphics.drawable.Drawable
import android.os.Handler
import android.os.Looper
import android.util.LruCache
import android.util.TypedValue
import android.view.Gravity
import android.view.Menu
import android.view.MenuItem
import android.view.View
import android.widget.TextView
import androidx.appcompat.widget.Toolbar
import androidx.core.content.ContextCompat
import androidx.core.graphics.drawable.RoundedBitmapDrawableFactory
import com.google.android.material.appbar.MaterialToolbar
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.config.Hotwire
import dev.hotwire.navigation.destinations.HotwireDestination
import java.net.HttpURLConnection
import java.net.URL
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "button" (docs/features/mobile-apps/native-chrome.md "Top bar", web: native_nav_buttons_controller.js):
 * the page's native top bar. `connect` brings the layout and the buttons (id, title, side, style, icon name, the
 * avatar's picture); a tap replies with the button's id and the page clicks its own element. Every page sends a list,
 * an empty one too, so a screen never keeps an older page's buttons; only what was added here is removed.
 *
 * Layouts: `standard` (avatar left as the navigation icon, centred title, actions right), `search` (a search field
 * fills the middle), `large-title` (a large title left, every action right with the avatar last). The left of the
 * toolbar is Back on pushed screens - the server sends the avatar for tab roots only.
 */
class NavButtonComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private val addedIds = mutableListOf<Int>()
    private var addedView: View? = null

    override fun onReceive(message: Message) {
        if (message.event != "connect") return

        val (layout, placeholder, buttons) = try {
            val json = JSONObject(message.jsonData)
            val list = json.getJSONArray("buttons")
            Triple(
                json.optString("layout", "standard"),
                json.optString("searchPlaceholder"),
                (0 until list.length()).map { index ->
                    val button = list.getJSONObject(index)
                    NavButtons.Button(
                        id = button.getString("id"),
                        title = button.getString("title"),
                        side = button.optString("side", "right"),
                        androidImage = button.text("androidImage"),
                        style = button.optString("style", "icon"),
                        imageUrl = button.text("imageUrl"),
                        initials = button.text("initials")
                    )
                }
            )
        } catch (e: JSONException) {
            return
        }

        show(layout, placeholder, buttons)
    }

    private fun JSONObject.text(name: String): String? = NavButtons.text(this, name)

    private fun show(layout: String, placeholder: String, buttons: List<NavButtons.Button>) {
        val toolbar = delegate.destination.toolbarForNavigation() ?: return
        val context = toolbar.context

        addedIds.forEach { toolbar.menu.removeItem(it) }
        addedIds.clear()
        addedView?.let { toolbar.removeView(it) }
        addedView = null

        (toolbar as? MaterialToolbar)?.isTitleCentered = layout == "standard" && buttons.isNotEmpty()

        val avatar = buttons.firstOrNull { it.style == "avatar" }
        if (avatar != null && avatar.side == "left") {
            toolbar.navigationContentDescription = avatar.title
            toolbar.setNavigationOnClickListener { tap(avatar.id) }
            loadAvatar(context, avatar) { toolbar.navigationIcon = it }
        }

        buttons.firstOrNull { it.side == "center" }?.let { search ->
            toolbar.title = ""
            val field = searchField(context, placeholder.ifEmpty { search.title }) { tap(search.id) }
            toolbar.addView(field, Toolbar.LayoutParams(Toolbar.LayoutParams.MATCH_PARENT, dp(context, 40)).apply {
                gravity = Gravity.CENTER_VERTICAL
                marginEnd = dp(context, 8)
            })
            addedView = field
        }

        if (layout == "large-title") {
            toolbar.setTitleTextAppearance(context, com.google.android.material.R.style.TextAppearance_Material3_HeadlineSmall)
        }

        NavButtons.ordered(buttons.filter { it.side == "right" || (it.side == "left" && it.style != "avatar") }).forEachIndexed { index, button ->
            val itemId = MENU_ID_BASE + index
            toolbar.menu.add(Menu.NONE, itemId, index, button.title).apply {
                // The icons carry their colours (the site's text grey, a brand-red dot for unread)
                NavButtons.iconFor(button.androidImage)?.let { setIcon(it) }
                contentDescription = button.title
                setShowAsAction(MenuItem.SHOW_AS_ACTION_ALWAYS)
                setOnMenuItemClickListener {
                    tap(button.id)
                    true
                }
                if (button.style == "avatar") {
                    loadAvatar(context, button) { icon = it }
                }
            }
            addedIds.add(itemId)
        }
    }

    private fun tap(id: String) {
        replyTo("connect", JSONObject().put("id", id).toString())
    }

    private fun loadAvatar(context: Context, button: NavButtons.Button, apply: (Drawable) -> Unit) {
        val fallback = button.initials?.let { Avatars.initials(context, it) }
            ?: ContextCompat.getDrawable(context, R.drawable.ic_nav_account)
        fallback?.let(apply)

        val url = button.imageUrl ?: return
        if (!NavButtons.isOwnImageHost(url, BuildConfig.BASE_URL)) return

        Avatars.load(context, url) { drawable -> drawable?.let(apply) }
    }

    private fun searchField(context: Context, placeholder: String, onTap: () -> Unit): View =
        TextView(context).apply {
            text = placeholder
            setTextColor(ContextCompat.getColor(context, R.color.msp_text_secondary))
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 15f)
            setCompoundDrawablesRelativeWithIntrinsicBounds(R.drawable.ic_nav_search, 0, 0, 0)
            compoundDrawablePadding = dp(context, 8)
            gravity = Gravity.CENTER_VERTICAL
            setPadding(dp(context, 12), 0, dp(context, 12), 0)
            background = ContextCompat.getDrawable(context, R.drawable.bg_search_field)
            isSingleLine = true
            contentDescription = placeholder
            setOnClickListener { onTap() }
        }

    private fun dp(context: Context, value: Int): Int = (value * context.resources.displayMetrics.density).toInt()

    private companion object {
        const val MENU_ID_BASE = 0x4d5000
    }
}

/** The signed-in player's picture for the bar: downloaded once per URL (cached for the process), round. */
object Avatars {
    private val cache = LruCache<String, Bitmap>(8)
    private val main = Handler(Looper.getMainLooper())

    fun load(context: Context, url: String, onLoaded: (Drawable?) -> Unit) {
        cache.get(url)?.let {
            onLoaded(round(context, it))
            return
        }

        Thread {
            val bitmap = try {
                val connection = URL(url).openConnection() as HttpURLConnection
                connection.connectTimeout = 10_000
                connection.readTimeout = 15_000
                connection.setRequestProperty("User-Agent", Hotwire.config.userAgent)
                val decoded = if (connection.responseCode == 200) connection.inputStream.use { BitmapFactory.decodeStream(it) } else null
                connection.disconnect()
                decoded
            } catch (e: Exception) {
                null
            }
            bitmap?.let { cache.put(url, it) }
            main.post { onLoaded(bitmap?.let { round(context, it) }) }
        }.start()
    }

    fun initials(context: Context, initials: String): Drawable {
        val size = (32 * context.resources.displayMetrics.density).toInt()
        val bitmap = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        val paint = Paint(Paint.ANTI_ALIAS_FLAG)
        paint.color = ContextCompat.getColor(context, R.color.msp_primary)
        canvas.drawCircle(size / 2f, size / 2f, size / 2f, paint)
        paint.color = 0xFFFFFFFF.toInt()
        paint.textSize = size * 0.45f
        paint.typeface = Typeface.DEFAULT_BOLD
        paint.textAlign = Paint.Align.CENTER
        val baseline = size / 2f - (paint.descent() + paint.ascent()) / 2f
        canvas.drawText(initials.take(1), size / 2f, baseline, paint)
        return round(context, bitmap)
    }

    private fun round(context: Context, bitmap: Bitmap): Drawable {
        val size = (32 * context.resources.displayMetrics.density).toInt()
        val scaled = Bitmap.createScaledBitmap(bitmap, size, size, true)
        return RoundedBitmapDrawableFactory.create(context.resources, scaled).apply { isCircular = true }
    }
}

/** Pure helpers of NavButtonComponent (JVM-tested). */
object NavButtons {
    data class Button(
        val id: String,
        val title: String,
        val side: String,
        val androidImage: String?,
        val style: String = "icon",
        val imageUrl: String? = null,
        val initials: String? = null
    )

    /** The bundled icons a page may name; anything else shows the title. */
    private val icons = mapOf(
        "search" to R.drawable.ic_nav_search,
        "notifications" to R.drawable.ic_nav_notifications,
        "notifications_unread" to R.drawable.ic_nav_notifications_unread,
        "scan" to R.drawable.ic_nav_scan,
        "messages" to R.drawable.ic_nav_messages,
        "messages_unread" to R.drawable.ic_nav_messages_unread,
        "share" to R.drawable.ic_nav_share,
        "more" to R.drawable.ic_nav_more,
        "account" to R.drawable.ic_nav_account,
    )

    /**
     * An optional text of the page's JSON: the page sends `null` for a missing one (a guest's avatar has no initials
     * nor picture), and Android's optString() turns that into the text "null" - the guest avatar showed an "n".
     */
    fun text(json: JSONObject, name: String): String? = if (json.isNull(name)) null else json.optString(name).ifEmpty { null }

    fun iconFor(name: String?): Int? = name?.let { icons[it] }

    /** Left ones first, then the right ones; the toolbar lays them out from the left of its action area. */
    fun ordered(buttons: List<Button>): List<Button> =
        buttons.filter { it.side == "left" } + buttons.filter { it.side != "left" }

    /** A picture of the app's own site or its image host only (`img.myspeedpuzzling.com`, localhost in debug). */
    fun isOwnImageHost(url: String, baseUrl: String): Boolean {
        val parsed = try { java.net.URI(url) } catch (e: Exception) { return false }
        val host = parsed.host ?: return false
        val scheme = parsed.scheme
        val own = try { java.net.URI(baseUrl).host } catch (e: Exception) { null } ?: return false
        val site = own.split(".").takeLast(2).joinToString(".")
        return (scheme == "https" || scheme == "http") && (host == own || host == site || host.endsWith(".$site"))
    }
}
