package com.myspeedpuzzling.app

import android.app.Activity
import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.graphics.BitmapFactory
import android.net.Uri
import android.os.Environment
import android.provider.MediaStore
import android.util.Log
import androidx.core.content.FileProvider
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import java.io.File
import java.util.concurrent.Executors
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "picture-share" (docs/features/mobile-apps/share-studio.md, web: assets/native_pictures.js; iOS
 * PictureShareComponent.swift): pictures drawn in the page come straight here, in parts (PictureInbox), then one `share`, `save`
 * or `story` for all of them. Every message is answered by its own id (`message.replacing`): the library remembers only the last
 * one per event. Android never tells whether something was shared, so `share` says `opened` and no more.
 */
class PictureShareComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private var inbox: PictureInbox? = null

    override fun onReceive(message: Message) {
        val data = try {
            JSONObject(message.jsonData)
        } catch (e: JSONException) {
            return
        }
        // Dozens of parts would push everything else out of the trail
        if (message.event != "picture") ShellTrail.bridge(message)
        val activity = delegate.destination.fragment.activity ?: return

        if (message.event == "connect") {
            replyWith(message.replacing(jsonData = PictureShare.abilities(SiteImages.canSave(), InstagramStory.isThere(activity))))
            return
        }

        WORK.execute {
            val answer = try {
                answer(activity, message.event, data)
            } catch (e: Exception) {
                Log.d("PictureShare", "${message.event} failed", e)
                PictureShare.FAILED
            } ?: return@execute
            activity.runOnUiThread {
                if (!activity.isDestroyed) replyWith(message.replacing(jsonData = PictureShare.reply(answer)))
            }
        }
    }

    private fun answer(activity: Activity, event: String, data: JSONObject): String? {
        val inbox = this.inbox ?: PictureInbox(activity.cacheDir, readable = PictureShare::isPicture).also { this.inbox = it }

        if (event == "picture") {
            return if (PictureShare.part(data)?.let(inbox::receive) == true) PictureShare.RECEIVED else PictureShare.REFUSED
        }

        val files = inbox.pictures(data.optString("batch")) ?: return PictureShare.FAILED
        return when (event) {
            "save" -> when {
                !SiteImages.canSave() -> PictureShare.UNSUPPORTED
                PictureShare.saveAll(activity, files) -> PictureShare.SAVED
                else -> PictureShare.FAILED
            }
            "share" -> open(activity, PictureShare.shareIntent(activity, files), PictureShare.FAILED)
            "story" -> {
                val appId = data.optString("appId")
                if (!InstagramStory.isAppId(appId) || files.size > 2) return PictureShare.FAILED
                open(activity, InstagramStory.intent(activity, files, appId), InstagramStory.UNAVAILABLE, forResult = true)
            }
            else -> null
        }
    }

    /** The window opens from the UI thread; the answer waits for it, so `opened` is never said of one that did not */
    private fun open(activity: Activity, intent: Intent, missing: String, forResult: Boolean = false): String {
        val opened = java.util.concurrent.FutureTask {
            try {
                // Instagram looks at who started it (Meta's docs: startActivityForResult)
                if (forResult) activity.startActivityForResult(intent, 0) else activity.startActivity(intent)
                PictureShare.OPENED
            } catch (e: ActivityNotFoundException) {
                missing
            }
        }
        // Left meanwhile: nothing opens over the next page
        activity.runOnUiThread { if (delegate.destination.fragment.isAdded) opened.run() else opened.cancel(false) }

        return opened.get()
    }

    companion object {
        const val NAME = "picture-share"

        /** One picture after another, off the UI thread */
        private val WORK = Executors.newSingleThreadExecutor()
    }
}

/** The contract's words and the parts of it that need no screen */
object PictureShare {
    const val RECEIVED = "received"
    const val REFUSED = "refused"
    const val OPENED = "opened"
    const val SAVED = "saved"
    const val UNSUPPORTED = "unsupported"
    const val FAILED = "failed"

    fun reply(result: String): String = """{"result":"$result"}"""

    fun abilities(saves: Boolean, stories: Boolean): String = """{"saves":$saves,"stories":$stories}"""

    /** Null = something is missing or of another kind: refused like any other part that does not fit */
    fun part(data: JSONObject): PictureInbox.Part? = try {
        PictureInbox.Part(data.getString("batch"), data.getInt("index"), data.getInt("count"), data.getString("type"), data.getInt("part"), data.getInt("parts"), data.getString("data"))
    } catch (e: JSONException) {
        null
    }

    fun isPicture(file: File, type: String): Boolean {
        val bounds = BitmapFactory.Options().apply { inJustDecodeBounds = true }
        BitmapFactory.decodeFile(file.path, bounds)

        return bounds.outMimeType == type && bounds.outWidth in 1..PictureInbox.MAX_SIDE && bounds.outHeight in 1..PictureInbox.MAX_SIDE
    }

    fun uriOf(context: Context, file: File): Uri = FileProvider.getUriForFile(context, "${context.packageName}.share", file)

    /** One type for all of them, as the share window wants it */
    fun typeOfAll(files: List<File>): String = files.map(SiteImages::mimeType).distinct().singleOrNull() ?: "image/*"

    /** The system share window: one picture, or several in their order. ClipData is what lets the window show them and the app read them */
    fun shareIntent(context: Context, files: List<File>): Intent {
        val uris = files.map { uriOf(context, it) }
        val send = if (uris.size == 1) {
            Intent(Intent.ACTION_SEND).putExtra(Intent.EXTRA_STREAM, uris.first())
        } else {
            Intent(Intent.ACTION_SEND_MULTIPLE).putParcelableArrayListExtra(Intent.EXTRA_STREAM, ArrayList(uris))
        }
        send.type = typeOfAll(files)
        send.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        send.clipData = ClipData.newUri(context.contentResolver, SiteImages.SHARED_NAME, uris.first()).apply {
            uris.drop(1).forEach { addItem(ClipData.Item(it)) }
        }

        return Intent.createChooser(send, null)
    }

    /** All of them or none: hidden (pending) until the last one is written. A second apart, so a gallery keeps their order */
    fun saveAll(context: Context, files: List<File>, now: Long = System.currentTimeMillis()): Boolean {
        val resolver = context.contentResolver
        val saved = mutableListOf<Uri>()
        return try {
            files.forEachIndexed { index, file ->
                val uri = resolver.insert(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, ContentValues().apply {
                    put(MediaStore.Images.Media.DISPLAY_NAME, SiteImages.savedName(null, file.extension, now + index * 1000L))
                    put(MediaStore.Images.Media.MIME_TYPE, SiteImages.mimeType(file))
                    put(MediaStore.Images.Media.RELATIVE_PATH, "${Environment.DIRECTORY_PICTURES}/${SiteImages.SHARED_NAME}")
                    put(MediaStore.Images.Media.DATE_TAKEN, now + index * 1000L)
                    put(MediaStore.Images.Media.IS_PENDING, 1)
                }) ?: error("No place for the picture")
                saved += uri
                resolver.openOutputStream(uri)?.use { output -> file.inputStream().use { it.copyTo(output) } } ?: error("No stream")
            }
            saved.forEach { resolver.update(it, ContentValues().apply { put(MediaStore.Images.Media.IS_PENDING, 0) }, null, null) }
            true
        } catch (e: Exception) {
            Log.d("PictureShare", "Not saved", e)
            saved.forEach { resolver.delete(it, null, null) }
            false
        }
    }
}

/**
 * Instagram's own story editor (share-studio.md "Instagram stories", Meta's "Sharing to stories"): the photo as the background,
 * our label as a sticker the player can move. The App ID comes from the page (`INSTAGRAM_STORIES_APP_ID`), never from here.
 */
object InstagramStory {
    const val PACKAGE = "com.instagram.android"
    const val UNAVAILABLE = "unavailable"
    private const val ACTION = "com.instagram.share.ADD_TO_STORY"

    /** Visible to us through `<queries>` in the manifest */
    fun isThere(context: Context): Boolean =
        Intent(ACTION).setType("image/jpeg").setPackage(PACKAGE).resolveActivity(context.packageManager) != null

    fun isAppId(appId: String): Boolean = appId.length in 1..32 && appId.all { it in '0'..'9' }

    fun intent(context: Context, files: List<File>, appId: String): Intent {
        val ground = PictureShare.uriOf(context, files.first())
        val intent = Intent(ACTION)
            // Only Instagram itself, not another app that says it answers to this
            .setPackage(PACKAGE)
            .putExtra("source_application", appId)
            .setDataAndType(ground, SiteImages.mimeType(files.first()))
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        files.getOrNull(1)?.let {
            val sticker = PictureShare.uriOf(context, it)
            intent.putExtra("interactive_asset_uri", sticker)
            context.grantUriPermission(PACKAGE, sticker, Intent.FLAG_GRANT_READ_URI_PERMISSION)
        }

        return intent
    }
}
