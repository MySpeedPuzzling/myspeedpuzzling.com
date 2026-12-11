package com.myspeedpuzzling.app

import android.app.Activity
import android.content.Intent
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "share" (docs/features/mobile-apps/native-chrome.md WP13; Android's WebView has no navigator.share):
 * the system share sheet for a link (a puzzle, a profile) or an image of this site (the result card). An image is
 * downloaded from the app's own site only (a path the page names), into the cache, and shared through our FileProvider.
 */
class ShareComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "share") return

        val data = try {
            JSONObject(message.jsonData)
        } catch (e: JSONException) {
            return
        }
        val activity = delegate.destination.fragment.activity ?: return
        val title = data.optString("title").ifEmpty { null }
        val imagePath = data.optString("imageUrl").ifEmpty { null }
        val link = data.optString("url").ifEmpty { null }

        if (imagePath != null && ShareUrls.isSitePath(imagePath)) {
            Thread {
                val file = SiteImages.download(activity.cacheDir, imagePath, SiteImages.SHARED_NAME)
                activity.runOnUiThread {
                    if (file != null) SiteImages.share(activity, file, title)
                }
            }.start()
            return
        }

        if (link != null && ShareUrls.isWebLink(link)) {
            shareLink(activity, link, title)
        }
    }
}

/** The system share sheet for a web link - ShareComponent and the link menu (LinkMenuComponent) */
fun shareLink(activity: Activity, link: String, title: String?) {
    val send = Intent(Intent.ACTION_SEND)
        .setType("text/plain")
        .putExtra(Intent.EXTRA_TEXT, link)
    title?.let { send.putExtra(Intent.EXTRA_SUBJECT, it).putExtra(Intent.EXTRA_TITLE, it) }
    activity.startActivity(Intent.createChooser(send, title))
}

/** Pure checks of ShareComponent (JVM-tested). */
object ShareUrls {
    fun isSitePath(path: String): Boolean = path.startsWith("/") && !path.startsWith("//") && !path.contains("\\")

    fun isWebLink(link: String): Boolean = link.startsWith("https://") || link.startsWith("http://")
}
