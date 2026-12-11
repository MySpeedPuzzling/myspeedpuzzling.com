package com.myspeedpuzzling.app

import android.app.Activity
import android.os.Build
import android.view.HapticFeedbackConstants
import android.view.LayoutInflater
import android.view.View
import android.widget.TextView
import android.widget.Toast
import com.google.android.material.bottomsheet.BottomSheetDialog
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import java.io.File
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "image-menu" (docs/features/mobile-apps/native-chrome.md "Image menu", web:
 * native_image_menu_controller.js): Android's WebView shows nothing on a long press of a picture, where Chrome offers
 * to share, save or copy it - a tester copies her result card into her own notes that way (2026-12-11). The page sends
 * `show` {imageUrl, title} for a picture of the site outside a link (a link's long press is LinkMenuComponent's); this
 * shows a Material 3 bottom sheet like the link menu's - Share image (the system sheet, as ShareComponent), Save image
 * (Pictures/MySpeedPuzzling, Android 10+), Copy image (the clipboard). The picture is downloaded from the site's path
 * only (SiteImages), once per action.
 */
class ImageMenuComponent(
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
        val path = data.optString("imageUrl")
        val title = data.optString("title").trim().ifEmpty { null }
        val fragment = delegate.destination.fragment
        val activity = fragment.activity ?: return
        // One menu at a time
        // A picture the app may download (the site, the images host); any other gets nothing, as the WebView gives
        if (SiteImages.sourceOf(path) == null || shown?.isShowing == true) return

        // The long press landed: the system's own long-press tick, as a native list's context menu gives
        fragment.view?.performHapticFeedback(HapticFeedbackConstants.LONG_PRESS)
        show(activity, path, title)
    }

    private var shown: BottomSheetDialog? = null

    private fun show(activity: Activity, path: String, title: String?) {
        val sheet = BottomSheetDialog(activity)
        val view = LayoutInflater.from(activity).inflate(R.layout.msp_image_menu, null)

        view.findViewById<TextView>(R.id.msp_image_menu_title).apply {
            text = title ?: ""
            visibility = if (title == null) View.GONE else View.VISIBLE
        }
        view.findViewById<TextView>(R.id.msp_image_menu_share).setOnClickListener {
            sheet.dismiss()
            withImage(activity, path, SiteImages.SHARED_NAME) { SiteImages.share(activity, it, title) }
        }
        view.findViewById<TextView>(R.id.msp_image_menu_save).apply {
            visibility = if (SiteImages.canSave()) View.VISIBLE else View.GONE
            setOnClickListener {
                sheet.dismiss()
                withImage(activity, path, SiteImages.SHARED_NAME) { file ->
                    val saved = SiteImages.save(activity, file, SiteImages.savedName(title, file.extension, System.currentTimeMillis()))
                    toast(activity, if (saved) R.string.image_menu_saved else R.string.image_menu_failed)
                }
            }
        }
        view.findViewById<TextView>(R.id.msp_image_menu_copy).setOnClickListener {
            sheet.dismiss()
            withImage(activity, path, SiteImages.COPIED_NAME) { file ->
                // Android 13+ shows its own confirmation of every copy - a second one would be noise
                if (!SiteImages.copy(activity, file, title)) {
                    toast(activity, R.string.image_menu_failed)
                } else if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
                    toast(activity, R.string.image_menu_copied)
                }
            }
        }

        sheet.setContentView(view)
        sheet.show()
        shown = sheet
    }

    /** The picture downloaded off the main thread, then [action] on it - or a short message when it cannot be had */
    private fun withImage(activity: Activity, path: String, name: String, action: (File) -> Unit) {
        Thread {
            val file = SiteImages.download(activity.cacheDir, path, name)
            activity.runOnUiThread {
                if (activity.isFinishing || activity.isDestroyed) return@runOnUiThread
                if (file != null) action(file) else toast(activity, R.string.image_menu_failed)
            }
        }.start()
    }

    private fun toast(activity: Activity, text: Int) {
        Toast.makeText(activity, text, Toast.LENGTH_SHORT).show()
    }

    companion object {
        const val NAME = "image-menu"
    }
}
