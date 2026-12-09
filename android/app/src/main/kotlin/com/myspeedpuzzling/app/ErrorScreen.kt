package com.myspeedpuzzling.app

import android.annotation.SuppressLint
import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.util.Log
import android.view.LayoutInflater
import android.view.View
import android.widget.Button
import android.widget.ImageView
import android.widget.TextView
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.turbo.errors.HttpError
import dev.hotwire.core.turbo.errors.LoadError
import dev.hotwire.core.turbo.errors.VisitError
import dev.hotwire.core.turbo.errors.WebError
import java.net.HttpURLConnection
import java.net.URL
import java.util.Date
import org.json.JSONObject

/**
 * What went wrong when a page did not load, in the words the player sees (docs/features/mobile-apps/native-chrome.md,
 * V1-PLAN WP12) - instead of Hotwire's English "Error loading page" with the technical description. Also the `kind`
 * the visit-error beacon reports. Mirrors ios/MySpeedPuzzling/ErrorScreen.swift.
 */
enum class ErrorKind(val key: String) {
    OFFLINE("offline"), TIMEOUT("timeout"), NOT_FOUND("not_found"), FORBIDDEN("forbidden"), SERVER("server"), GENERIC("generic");

    companion object {
        fun of(statusCode: Int?, isTimeout: Boolean, isNetwork: Boolean): ErrorKind = when {
            isTimeout -> TIMEOUT
            isNetwork -> OFFLINE
            // A Turbo visit whose request got no answer at all (Turbo's status 0, which Hotwire Android 1.4.1 passes on
            // as -1 after its own check for a cross-origin redirect - a tap after the phone went offline); iOS shows it
            // as offline too (ErrorScreen.swift, error code 0)
            statusCode != null && statusCode <= 0 -> OFFLINE
            statusCode == 404 || statusCode == 410 -> NOT_FOUND
            statusCode == 401 || statusCode == 403 -> FORBIDDEN
            statusCode != null && statusCode in 500..599 -> SERVER
            else -> GENERIC
        }

        // Offline only when the network says so; a TLS failure or anything else is ours to fix (and reported)
        fun of(error: VisitError): ErrorKind = of(
            statusCode = (error as? HttpError)?.statusCode,
            isTimeout = error is WebError.Timeout,
            isNetwork = error is WebError.HostLookup || error is WebError.Connect || error is WebError.IO
        )
    }
}

object ErrorScreen {
    /**
     * The error view of MspWebFragment / MspWebBottomSheetFragment; "Try again" runs [retry]. [location] is the page
     * that failed: a refusal or a page without Turbo may be the site's protection answering instead of the page, which
     * one extra request tells (BlockCheck.kt) - the view shows a spinner meanwhile. A 429 is a limit by itself.
     */
    @SuppressLint("InflateParams")
    fun create(inflater: LayoutInflater, error: VisitError, location: String?, retry: () -> Unit): View {
        val view = inflater.inflate(R.layout.msp_error, null)
        val statusCode = (error as? HttpError)?.statusCode
        val limit = BlockClassifier.limitReport(statusCode)

        when {
            limit != null -> showBlocked(view, limit, location, retry)
            BlockClassifier.shouldProbe(
                statusCode,
                // Hotwire reports a page without Turbo as "not ready" and then "not present"
                turboMissing = error is LoadError.NotPresent || error is LoadError.NotReady
            ) -> {
                showChecking(view)
                BlockProbe.check(location) { report ->
                    if (report != null) showBlocked(view, report, location, retry) else showPlain(view, error, retry)
                }
            }
            else -> showPlain(view, error, retry)
        }

        return view
    }

    private fun showChecking(view: View) {
        content(view).forEach { it.visibility = View.GONE }
        view.findViewById<View>(R.id.msp_error_progress).visibility = View.VISIBLE
    }

    private fun content(view: View): List<View> = listOf(
        R.id.msp_error_icon, R.id.msp_error_title, R.id.msp_error_message, R.id.msp_error_verify, R.id.msp_error_retry,
        R.id.msp_error_retry_secondary, R.id.msp_error_support
    ).map { view.findViewById(it) }

    private fun showPlain(view: View, error: VisitError, retry: () -> Unit) {
        val kind = ErrorKind.of(error)
        view.findViewById<View>(R.id.msp_error_progress).visibility = View.GONE
        view.findViewById<View>(R.id.msp_error_icon).visibility = View.VISIBLE
        view.findViewById<View>(R.id.msp_error_title).visibility = View.VISIBLE
        view.findViewById<View>(R.id.msp_error_message).visibility = View.VISIBLE

        view.findViewById<ImageView>(R.id.msp_error_icon).setImageResource(
            when (kind) {
                ErrorKind.OFFLINE -> R.drawable.ic_error_offline
                else -> R.drawable.ic_error_warning
            }
        )
        view.findViewById<TextView>(R.id.msp_error_title).setText(
            when (kind) {
                ErrorKind.OFFLINE -> R.string.msp_error_offline_title
                ErrorKind.TIMEOUT -> R.string.msp_error_timeout_title
                ErrorKind.NOT_FOUND -> R.string.msp_error_not_found_title
                ErrorKind.FORBIDDEN -> R.string.msp_error_forbidden_title
                ErrorKind.SERVER -> R.string.msp_error_server_title
                ErrorKind.GENERIC -> R.string.msp_error_generic_title
            }
        )
        view.findViewById<TextView>(R.id.msp_error_message).setText(
            when (kind) {
                ErrorKind.OFFLINE -> R.string.msp_error_offline_message
                ErrorKind.TIMEOUT -> R.string.msp_error_timeout_message
                ErrorKind.NOT_FOUND -> R.string.msp_error_not_found_message
                ErrorKind.FORBIDDEN -> R.string.msp_error_forbidden_message
                ErrorKind.SERVER -> R.string.msp_error_server_message
                ErrorKind.GENERIC -> R.string.msp_error_generic_message
            }
        )
        view.findViewById<Button>(R.id.msp_error_retry).apply {
            // Trying again cannot help a missing page or a refused one
            visibility = if (kind == ErrorKind.NOT_FOUND || kind == ErrorKind.FORBIDDEN) View.GONE else View.VISIBLE
            setOnClickListener { retryAfresh(retry) }
        }
    }

    /**
     * "Blocked by the site's protection": what happened (neutral - nobody did anything wrong), Verify for a check a
     * person can pass, Try again, Contact support
     */
    private fun showBlocked(view: View, report: BlockReport, location: String?, retry: () -> Unit) {
        view.findViewById<View>(R.id.msp_error_progress).visibility = View.GONE
        view.findViewById<ImageView>(R.id.msp_error_icon).apply {
            setImageResource(R.drawable.ic_error_shield)
            visibility = View.VISIBLE
        }
        view.findViewById<TextView>(R.id.msp_error_title).apply {
            setText(R.string.msp_blocked_title)
            visibility = View.VISIBLE
        }
        view.findViewById<TextView>(R.id.msp_error_message).apply {
            setText(messageOf(report.kind))
            visibility = View.VISIBLE
        }

        val verify = report.kind.canVerify
        view.findViewById<Button>(R.id.msp_error_verify).apply {
            visibility = if (verify) View.VISIBLE else View.GONE
            setOnClickListener {
                VerifyDialog.show(view, BlockClassifier.probeUrl(location, BuildConfig.BASE_URL)) { retry() }
            }
        }
        view.findViewById<Button>(R.id.msp_error_retry).apply {
            visibility = if (verify) View.GONE else View.VISIBLE
            setOnClickListener { retryAfresh(retry) }
        }
        view.findViewById<Button>(R.id.msp_error_retry_secondary).apply {
            visibility = if (verify) View.VISIBLE else View.GONE
            setOnClickListener { retryAfresh(retry) }
        }
        view.findViewById<Button>(R.id.msp_error_support).apply {
            visibility = View.VISIBLE
            setOnClickListener { contactSupport(view.context, report, location) }
        }
    }

    fun messageOf(kind: BlockKind): Int = when (kind) {
        BlockKind.CAPTCHA, BlockKind.CHALLENGE -> R.string.msp_blocked_verify_message
        BlockKind.BANNED, BlockKind.BLOCKED -> R.string.msp_blocked_blocked_message
        BlockKind.LIMITED -> R.string.msp_blocked_limited_message
    }

    private fun retryAfresh(retry: () -> Unit) {
        BlockProbe.forget()
        retry()
    }

    private fun contactSupport(context: Context, report: BlockReport, location: String?) {
        val details = SupportMail.details(
            report, location, "Android", "${BuildConfig.VERSION_NAME} (${BuildConfig.VERSION_CODE})", Date()
        )
        val uri = SupportMail.uri(
            context.getString(R.string.msp_blocked_mail_subject),
            context.getString(R.string.msp_blocked_mail_intro),
            details
        )
        try {
            context.startActivity(Intent(Intent.ACTION_SENDTO, Uri.parse(uri)))
        } catch (_: ActivityNotFoundException) {
            // No mail app: the address and the details go to the clipboard instead
            context.getSystemService(ClipboardManager::class.java)
                ?.setPrimaryClip(ClipData.newPlainText(SupportMail.ADDRESS, "${SupportMail.ADDRESS}\n\n$details"))
            MaterialAlertDialogBuilder(context)
                .setTitle(R.string.msp_blocked_mail_failed_title)
                .setMessage(context.getString(R.string.msp_blocked_mail_failed_message, SupportMail.ADDRESS))
                .setPositiveButton(R.string.msp_blocked_mail_failed_ok, null)
                .show()
        }
    }
}

/**
 * Tells our server that a page failed to load in the app (the crash report only gets a breadcrumb, ShellTrail): the URL, the kind of
 * failure, the HTTP status, the app version (in the user agent). Fire and forget; offline it cannot arrive.
 */
object VisitErrorBeacon {
    fun send(location: String, error: VisitError) {
        val kind = ErrorKind.of(error)
        if (kind == ErrorKind.OFFLINE) return

        val body = JSONObject()
            .put("url", location)
            .put("kind", kind.key)
            .put("status", (error as? HttpError)?.statusCode ?: 0)
            .toString()

        Thread {
            try {
                val connection = URL("${BuildConfig.BASE_URL}/native/visit-error").openConnection() as HttpURLConnection
                connection.requestMethod = "POST"
                connection.connectTimeout = 10_000
                connection.readTimeout = 10_000
                connection.doOutput = true
                connection.setRequestProperty("Content-Type", "application/json")
                connection.setRequestProperty("User-Agent", Hotwire.config.userAgent)
                connection.outputStream.use { it.write(body.toByteArray()) }
                connection.responseCode
                connection.disconnect()
            } catch (e: Exception) {
                Log.d("VisitErrorBeacon", "Not sent", e)
            }
        }.start()
    }
}
