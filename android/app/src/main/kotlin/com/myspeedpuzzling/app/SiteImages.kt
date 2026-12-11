package com.myspeedpuzzling.app

import android.app.Activity
import android.content.ClipData
import android.content.ClipboardManager
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import android.util.Log
import androidx.core.content.FileProvider
import dev.hotwire.core.config.Hotwire
import java.io.File
import java.net.HttpURLConnection
import java.net.URL

/**
 * A picture of the app's own site, for the share sheet (ShareComponent) and the long-press image menu
 * (ImageMenuComponent): downloaded from a path of the site only - never from a URL a page hands over - into
 * `cache/shared` (res/xml/share_paths.xml), and handed on through our FileProvider.
 */
object SiteImages {
    /** The file the share sheet gets (one at a time; the next share replaces it) */
    const val SHARED_NAME = "MySpeedPuzzling"

    /** The file the clipboard points to - its own, so a later share does not change what was copied */
    const val COPIED_NAME = "MySpeedPuzzling-copied"

    private const val SAVED_FOLDER = "MySpeedPuzzling"

    /**
     * Where a picture the page names is downloaded from: a site path (ShareUrls.isSitePath) on the site, or a URL on the
     * images host (puzzle pictures) as it is - nothing else, the page never makes the app fetch from anywhere
     */
    fun sourceOf(image: String, baseUrl: String = BuildConfig.BASE_URL, imagesUrl: String = BuildConfig.IMAGES_URL): String? {
        if (ShareUrls.isSitePath(image)) return baseUrl.trimEnd('/') + image
        if (image.contains("\\") || image.contains("@")) return null
        val images = imagesUrl.trimEnd('/')

        return if (image.startsWith("$images/") && image.length > images.length + 1) image else null
    }

    /** Downloads the picture [image] (a site path or an images-host URL - [sourceOf]) into the cache as [name] + its extension */
    fun download(cacheDir: File, image: String, name: String): File? = try {
        val source = sourceOf(image) ?: return null
        val connection = URL(source).openConnection() as HttpURLConnection
        connection.connectTimeout = 10_000
        connection.readTimeout = 20_000
        connection.setRequestProperty("User-Agent", Hotwire.config.userAgent)
        val file = if (connection.responseCode == 200) {
            val extension = extensionOf(connection.contentType)
            File(cacheDir, "shared").apply { mkdirs() }.resolve("$name.$extension").also { target ->
                connection.inputStream.use { input -> target.outputStream().use { input.copyTo(it) } }
            }
        } else {
            null
        }
        connection.disconnect()
        file
    } catch (e: Exception) {
        Log.d("SiteImages", "Image not downloaded", e)
        null
    }

    /**
     * The file's extension from the answer's type: the images host serves WebP whatever the URL's ending says (a
     * `.png` puzzle picture arrives as image/webp), so the name and the type saved, shared or copied follow the bytes
     */
    fun extensionOf(contentType: String?): String = when (contentType?.substringBefore(';')?.trim()?.lowercase()) {
        "image/png" -> "png"
        "image/webp" -> "webp"
        "image/gif" -> "gif"
        "image/avif" -> "avif"
        else -> "jpg"
    }

    fun mimeType(file: File): String = when (file.extension.lowercase()) {
        "png" -> "image/png"
        "webp" -> "image/webp"
        "gif" -> "image/gif"
        "avif" -> "image/avif"
        else -> "image/jpeg"
    }

    private fun uriOf(activity: Activity, file: File): Uri =
        FileProvider.getUriForFile(activity, "${activity.packageName}.share", file)

    /** The system share sheet with the picture */
    fun share(activity: Activity, file: File, title: String?) {
        val send = Intent(Intent.ACTION_SEND)
            .setType(mimeType(file))
            .putExtra(Intent.EXTRA_STREAM, uriOf(activity, file))
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        activity.startActivity(Intent.createChooser(send, title))
    }

    /**
     * The picture on the clipboard, as a browser's "Copy image" puts it: a content URI of our FileProvider - the
     * clipboard grants the app that pastes it the right to read it. Android 13+ confirms a copy itself.
     */
    fun copy(activity: Activity, file: File, title: String?): Boolean {
        val clipboard = activity.getSystemService(Context.CLIPBOARD_SERVICE) as? ClipboardManager ?: return false
        clipboard.setPrimaryClip(ClipData.newUri(activity.contentResolver, title ?: file.name, uriOf(activity, file)))
        return true
    }

    /** Saving needs no permission from Android 10 on (MediaStore); Android 9 would ask for storage - no Save there */
    fun canSave(): Boolean = Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q

    /** Into the phone's Pictures/MySpeedPuzzling, where the gallery apps find it */
    fun save(context: Context, file: File, displayName: String): Boolean {
        if (!canSave()) return false
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.Images.Media.DISPLAY_NAME, displayName)
            put(MediaStore.Images.Media.MIME_TYPE, mimeType(file))
            put(MediaStore.Images.Media.RELATIVE_PATH, "${Environment.DIRECTORY_PICTURES}/$SAVED_FOLDER")
            put(MediaStore.Images.Media.IS_PENDING, 1)
        }
        val uri = resolver.insert(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, values) ?: return false
        return try {
            resolver.openOutputStream(uri)?.use { output -> file.inputStream().use { it.copyTo(output) } } ?: error("No stream")
            resolver.update(uri, ContentValues().apply { put(MediaStore.Images.Media.IS_PENDING, 0) }, null, null)
            true
        } catch (e: Exception) {
            Log.d("SiteImages", "Image not saved", e)
            resolver.delete(uri, null, null)
            false
        }
    }

    /** The saved file's name: what the picture is, without characters a file name cannot hold, and the time */
    fun savedName(title: String?, extension: String, now: Long): String {
        val base = (title ?: "")
            .replace(Regex("[\\\\/:*?\"<>|\\p{Cntrl}]"), "")
            .replace(Regex("\\s+"), " ")
            .trim()
            .take(60)
            .ifEmpty { SHARED_NAME }
        return "$base $now.$extension"
    }
}
