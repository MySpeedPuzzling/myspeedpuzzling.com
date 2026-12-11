package com.myspeedpuzzling.app

import android.os.Build
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "image-actions" (docs/features/mobile-apps/native-chrome.md "Image actions", web:
 * result_share_controller.js - a result's share sheet, Jan 2026-12-11): Copy image and Save image of a picture the
 * page names, the buttons a tester asked for (she copies her result card into her notes). The page sends `copy` or
 * `save` {imageUrl, title}; the picture is downloaded from the site's paths or the images host only (SiteImages.sourceOf
 * - never a URL a page hands over), then put on the clipboard (a FileProvider content URI, as Chrome's "Copy image") or
 * saved to Pictures/MySpeedPuzzling (MediaStore, Android 10+). The answer goes back to the same event
 * {result: copied|saved|unsupported|failed, confirmed?} (ImageActions.reply) - the page says it in its own toast, except
 * a copy Android 13+ confirms itself.
 */
class ImageActionsComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        val event = message.event
        if (event != ImageActions.EVENT_COPY && event != ImageActions.EVENT_SAVE) return

        val data = try {
            JSONObject(message.jsonData)
        } catch (e: JSONException) {
            replyTo(event, ImageActions.reply(ImageActions.FAILED))
            return
        }
        val path = data.optString("imageUrl")
        val title = data.optString("title").trim().ifEmpty { null }
        val activity = delegate.destination.fragment.activity ?: run {
            // The screen is going away: still answer, so the page never waits for nothing
            replyTo(event, ImageActions.reply(ImageActions.FAILED))
            return
        }

        val refusal = ImageActions.refusal(event, SiteImages.sourceOf(path) != null, SiteImages.canSave())
        if (refusal != null) {
            replyTo(event, ImageActions.reply(refusal))
            return
        }

        // The copied picture keeps a file of its own, so a later share or save does not change what was copied
        val fileName = if (event == ImageActions.EVENT_COPY) SiteImages.COPIED_NAME else SiteImages.SHARED_NAME
        Thread {
            val file = SiteImages.download(activity.cacheDir, path, fileName)
            activity.runOnUiThread {
                if (activity.isFinishing || activity.isDestroyed) return@runOnUiThread
                val reply = when {
                    file == null -> ImageActions.reply(ImageActions.FAILED)
                    event == ImageActions.EVENT_COPY -> if (SiteImages.copy(activity, file, title)) {
                        ImageActions.reply(ImageActions.COPIED, confirmed = ImageActions.systemConfirmsCopies(Build.VERSION.SDK_INT))
                    } else {
                        ImageActions.reply(ImageActions.FAILED)
                    }
                    SiteImages.save(activity, file, SiteImages.savedName(title, file.extension, System.currentTimeMillis())) -> ImageActions.reply(ImageActions.SAVED)
                    else -> ImageActions.reply(ImageActions.FAILED)
                }
                replyTo(event, reply)
            }
        }.start()
    }

    companion object {
        const val NAME = "image-actions"
    }
}

/** Pure parts of ImageActionsComponent (JVM-tested): what is refused before any download, and the reply's JSON */
object ImageActions {
    const val EVENT_COPY = "copy"
    const val EVENT_SAVE = "save"

    const val COPIED = "copied"
    const val SAVED = "saved"
    const val UNSUPPORTED = "unsupported"
    const val FAILED = "failed"

    /** Null = go ahead; else the reply's result: a picture the app may not download, or a save Android 9 cannot make */
    fun refusal(event: String, downloadable: Boolean, canSave: Boolean): String? = when {
        !downloadable -> FAILED
        event == EVENT_SAVE && !canSave -> UNSUPPORTED
        else -> null
    }

    /** Android 13+ shows its own confirmation of every copy (with a preview of the picture) */
    fun systemConfirmsCopies(sdk: Int): Boolean = sdk >= Build.VERSION_CODES.TIRAMISU

    fun reply(result: String, confirmed: Boolean = false): String =
        if (confirmed) """{"result":"$result","confirmed":true}""" else """{"result":"$result"}"""
}
