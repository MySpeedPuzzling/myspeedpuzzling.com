package com.myspeedpuzzling.app

import android.Manifest
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.webkit.JsResult
import android.webkit.ValueCallback
import android.webkit.WebChromeClient.FileChooserParams
import android.webkit.WebView
import androidx.activity.result.contract.ActivityResultContracts
import androidx.core.content.ContextCompat
import androidx.fragment.app.Fragment
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.files.util.HotwireFileProvider
import dev.hotwire.core.turbo.session.Session
import dev.hotwire.core.turbo.webview.HotwireWebChromeClient
import dev.hotwire.navigation.destinations.HotwireDestination
import java.io.File
import java.io.IOException

/**
 * A camera that works in the web view's file picker (docs/features/result-photos.md "Camera on Android").
 *
 * Hotwire 1.4.1's FileChooserDelegate puts a Camera entry into its chooser for an image input, but
 * Android refuses ACTION_IMAGE_CAPTURE to an app that declares the CAMERA permission (we do - the web barcode scanner)
 * and was never granted it: the camera failed silently. And for `capture` ("take a photo now") Hotwire still opens a
 * chooser, where Chrome opens the camera at once. So, before Hotwire's picker:
 * - an image input with `capture` opens the camera straight away (the add form's "Take photo" tile);
 * - an input whose picker offers the camera asks for the CAMERA permission first (as Chrome does);
 * - refused: the picker without the camera (no dead entry), so photos can still be picked.
 */
enum class FileChooserStep { PICKER, PICKER_WITHOUT_CAMERA, CAMERA, ASK_CAMERA_PERMISSION }

object FileChooserCamera {
    /** `capture` on an image-only input: the camera, nothing else (W3C HTML Media Capture; Chrome's captureImage()) */
    fun takesPhotoDirectly(acceptTypes: List<String>, capture: Boolean): Boolean {
        val types = acceptTypes.map { it.trim().lowercase() }.filter { it.isNotEmpty() }

        return capture && types.isNotEmpty() && types.all { it.startsWith("image/") }
    }

    /** Hotwire 1.4.1's CameraCaptureDelegate.allowsCameraCapture(), copied: when its chooser carries a Camera entry */
    fun pickerOffersCamera(acceptTypes: List<String>, capture: Boolean): Boolean {
        val first = acceptTypes.firstOrNull()?.takeIf { it.isNotBlank() } ?: "*/*"
        val images = first == "image/*" || acceptTypes.contains("image/jpeg") || acceptTypes.contains("image/jpg")

        return images || (capture && first == "*/*")
    }

    /**
     * What the picker asks for when the camera was refused: an image-only input keeps showing every photo but loses
     * Hotwire's Camera - it checks only the first type for image/ + star, so `image/png` goes first and the wildcard after it
     * (Hotwire passes both as EXTRA_MIME_TYPES); any other input keeps its types, unless they would still bring the
     * camera (a JPEG among other types) - then every file
     */
    fun typesWithoutCamera(acceptTypes: List<String>): List<String> {
        val types = acceptTypes.map { it.trim() }.filter { it.isNotEmpty() }

        return when {
            types.isNotEmpty() && types.all { it.lowercase().startsWith("image/") } -> listOf("image/png", "image/*")
            types.isEmpty() || pickerOffersCamera(types, capture = false) -> listOf("*/*")
            else -> types
        }
    }

    /** A page of the app's own site (scheme, host and port of BASE_URL) - nobody else gets the camera from us */
    fun isOwnPage(url: String?, baseUrl: String): Boolean {
        val page = try { java.net.URI(url ?: return false) } catch (e: Exception) { return false }
        val own = try { java.net.URI(baseUrl) } catch (e: Exception) { return false }

        return page.scheme != null && page.host != null &&
            page.scheme.equals(own.scheme, ignoreCase = true) &&
            page.host.equals(own.host, ignoreCase = true) &&
            portOf(page) == portOf(own)
    }

    /** `https://host` and `https://host:443` are one origin */
    private fun portOf(uri: java.net.URI): Int = when {
        uri.port != -1 -> uri.port
        uri.scheme.equals("https", ignoreCase = true) -> 443
        uri.scheme.equals("http", ignoreCase = true) -> 80
        else -> -1
    }

    fun firstStep(acceptTypes: List<String>, capture: Boolean, cameraGranted: Boolean): FileChooserStep {
        val direct = takesPhotoDirectly(acceptTypes, capture)

        return when {
            !direct && !pickerOffersCamera(acceptTypes, capture) -> FileChooserStep.PICKER
            !cameraGranted -> FileChooserStep.ASK_CAMERA_PERMISSION
            direct -> FileChooserStep.CAMERA
            else -> FileChooserStep.PICKER
        }
    }

    fun afterAsking(acceptTypes: List<String>, capture: Boolean, granted: Boolean): FileChooserStep = when {
        !granted -> FileChooserStep.PICKER_WITHOUT_CAMERA
        takesPhotoDirectly(acceptTypes, capture) -> FileChooserStep.CAMERA
        else -> FileChooserStep.PICKER
    }
}

/**
 * Advertises, by its name in the user agent's `bridge-components: [...]`, that this shell's camera works in the file
 * picker (WebPhotoCamera): only then does the add form show its "Take photo" tile in the app - an older binary keeps its
 * file picker. Handles no message.
 */
class PhotoCameraCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "photo-camera"
    }
}

/** Hotwire's chrome client with WebPhotoCamera in front of its file picker, and the page's own verb on a question */
class MspWebChromeClient(session: Session, private val camera: WebPhotoCamera) : HotwireWebChromeClient(session) {
    override fun onShowFileChooser(
        webView: WebView,
        filePathCallback: ValueCallback<Array<Uri>>,
        fileChooserParams: FileChooserParams
    ): Boolean = camera.show(session, filePathCallback, fileChooserParams) { callback, params ->
        super.onShowFileChooser(webView, callback, params)
    }

    override fun onJsConfirm(view: WebView?, url: String?, message: String?, result: JsResult?): Boolean {
        if (view == null || result == null) return super.onJsConfirm(view, url, message, result)
        QuestionButton.ask(view.context, message.orEmpty(), result)
        return true
    }
}

/**
 * The permission prompt and the camera of one web screen. Created with the fragment (its launchers must be registered
 * before the fragment is created, like PushPermission's). Every request gets an answer - the WebView opens no picker
 * again until the last one was answered.
 */
class WebPhotoCamera(private val fragment: Fragment) {
    private var waitingCallback: ValueCallback<Array<Uri>>? = null
    private var photoFile: File? = null
    private var photoSession: Session? = null
    private var afterPermission: ((Boolean) -> Unit)? = null

    private val permission = fragment.registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        val next = afterPermission
        afterPermission = null
        next?.invoke(granted)
    }

    private val takePicture = fragment.registerForActivityResult(ActivityResultContracts.TakePicture()) { saved ->
        val callback = waitingCallback
        val file = photoFile
        val context = fragment.context
        // The WebView may have left our site while the camera was open - the photo goes to no other page
        val stillOurs = FileChooserCamera.isOwnPage(photoSession?.webView?.url, BuildConfig.BASE_URL)
        waitingCallback = null
        photoFile = null
        photoSession = null

        // Like Hotwire's own camera: a photo only when the camera wrote one
        val photo = if (saved && stillOurs && file != null && file.length() > 0L && context != null) {
            HotwireFileProvider.contentUriForFile(context, file)
        } else {
            null
        }

        callback?.onReceiveValue(photo?.let { arrayOf(it) })
    }

    fun show(
        session: Session,
        callback: ValueCallback<Array<Uri>>,
        params: FileChooserParams,
        picker: (ValueCallback<Array<Uri>>, FileChooserParams) -> Boolean
    ): Boolean {
        answerWaiting()

        val context = fragment.context
        // Not our site, or no screen: Hotwire's picker decides (it refuses an untrusted page itself - its check is
        // internal to Hotwire, lint RestrictedApi)
        if (context == null || !FileChooserCamera.isOwnPage(session.webView.url, BuildConfig.BASE_URL)) {
            return picker(callback, params)
        }

        val acceptTypes = params.acceptTypes?.toList().orEmpty()
        val capture = params.isCaptureEnabled
        val granted = ContextCompat.checkSelfPermission(context, Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED

        val step = FileChooserCamera.firstStep(acceptTypes, capture, granted)

        if (step != FileChooserStep.ASK_CAMERA_PERMISSION) {
            return run(session, step, callback, params, picker)
        }

        waitingCallback = callback
        afterPermission = { allowed ->
            val waiting = waitingCallback
            waitingCallback = null

            // Answered after the prompt: the WebView waits for the callback (Hotwire answers it when its picker fails)
            if (waiting != null) {
                run(session, FileChooserCamera.afterAsking(acceptTypes, capture, allowed), waiting, params, picker)
            }
        }

        return try {
            permission.launch(Manifest.permission.CAMERA)
            true
        } catch (e: IllegalStateException) {
            afterPermission = null
            waitingCallback = null
            picker(callback, PickerWithoutCamera(params))
        }
    }

    /**
     * Hotwire's picker answers the callback itself whenever it returns false (FileChooserDelegate.handleCancellation) -
     * never answer it a second time (the WebView throws on a duplicate answer)
     */
    private fun run(
        session: Session,
        step: FileChooserStep,
        callback: ValueCallback<Array<Uri>>,
        params: FileChooserParams,
        picker: (ValueCallback<Array<Uri>>, FileChooserParams) -> Boolean
    ): Boolean = when (step) {
        FileChooserStep.CAMERA -> takePhoto(session, callback) || picker(callback, PickerWithoutCamera(params))
        FileChooserStep.PICKER_WITHOUT_CAMERA -> picker(callback, PickerWithoutCamera(params))
        else -> picker(callback, params)
    }

    private fun takePhoto(session: Session, callback: ValueCallback<Array<Uri>>): Boolean {
        val context = fragment.context ?: return false
        val file = try {
            File.createTempFile("Capture_", ".jpg", HotwireFileProvider.directory(context))
        } catch (e: IOException) {
            return false
        }

        waitingCallback = callback
        photoFile = file
        photoSession = session

        return try {
            takePicture.launch(HotwireFileProvider.contentUriForFile(context, file))
            true
        } catch (e: ActivityNotFoundException) {
            forgetPhoto(file)
            false
        } catch (e: IllegalStateException) {
            forgetPhoto(file)
            false
        } catch (e: IllegalArgumentException) {
            forgetPhoto(file)
            false
        }
    }

    private fun forgetPhoto(file: File) {
        waitingCallback = null
        photoFile = null
        photoSession = null
        file.delete()
    }

    private fun answerWaiting() {
        waitingCallback?.onReceiveValue(null)
        waitingCallback = null
        afterPermission = null
        photoFile = null
        photoSession = null
    }
}

/** The same request with no Camera entry in Hotwire's chooser (FileChooserCamera.typesWithoutCamera, no `capture`) */
private class PickerWithoutCamera(private val params: FileChooserParams) : FileChooserParams() {
    override fun getMode(): Int = params.mode

    override fun getAcceptTypes(): Array<String> =
        FileChooserCamera.typesWithoutCamera(params.acceptTypes?.toList().orEmpty()).toTypedArray()

    override fun isCaptureEnabled(): Boolean = false

    override fun getTitle(): CharSequence? = params.title

    override fun getFilenameHint(): String? = params.filenameHint

    override fun createIntent(): Intent = params.createIntent()
}
