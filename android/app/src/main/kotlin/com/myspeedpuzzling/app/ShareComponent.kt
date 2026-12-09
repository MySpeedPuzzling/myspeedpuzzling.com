package com.myspeedpuzzling.app

import android.app.Activity
import android.content.Intent
import android.util.Log
import androidx.core.content.FileProvider
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.config.Hotwire
import dev.hotwire.navigation.destinations.HotwireDestination
import java.io.File
import java.net.HttpURLConnection
import java.net.URL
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
                val file = download(activity.cacheDir, imagePath)
                activity.runOnUiThread {
                    if (file != null) {
                        val uri = FileProvider.getUriForFile(activity, "${activity.packageName}.share", file)
                        val send = Intent(Intent.ACTION_SEND)
                            .setType(if (file.name.endsWith(".png")) "image/png" else "image/jpeg")
                            .putExtra(Intent.EXTRA_STREAM, uri)
                            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
                        activity.startActivity(Intent.createChooser(send, title))
                    }
                }
            }.start()
            return
        }

        if (link != null && ShareUrls.isWebLink(link)) {
            shareLink(activity, link, title)
        }
    }

    private fun download(cacheDir: File, path: String): File? = try {
        val connection = URL(BuildConfig.BASE_URL.trimEnd('/') + path).openConnection() as HttpURLConnection
        connection.connectTimeout = 10_000
        connection.readTimeout = 20_000
        connection.setRequestProperty("User-Agent", Hotwire.config.userAgent)
        val file = if (connection.responseCode == 200) {
            val extension = if (connection.contentType?.startsWith("image/png") == true) "png" else "jpg"
            File(cacheDir, "shared").apply { mkdirs() }.resolve("MySpeedPuzzling.$extension").also { target ->
                connection.inputStream.use { input -> target.outputStream().use { input.copyTo(it) } }
            }
        } else {
            null
        }
        connection.disconnect()
        file
    } catch (e: Exception) {
        Log.d("ShareComponent", "Image not downloaded", e)
        null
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
