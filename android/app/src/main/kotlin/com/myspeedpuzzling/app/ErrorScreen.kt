package com.myspeedpuzzling.app

import android.annotation.SuppressLint
import android.util.Log
import android.view.LayoutInflater
import android.view.View
import android.widget.Button
import android.widget.ImageView
import android.widget.TextView
import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.turbo.errors.HttpError
import dev.hotwire.core.turbo.errors.VisitError
import dev.hotwire.core.turbo.errors.WebError
import java.net.HttpURLConnection
import java.net.URL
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
    /** The error view of MspWebFragment / MspWebBottomSheetFragment; "Try again" runs [retry]. */
    @SuppressLint("InflateParams")
    fun create(inflater: LayoutInflater, error: VisitError, retry: () -> Unit): View {
        val kind = ErrorKind.of(error)
        val view = inflater.inflate(R.layout.msp_error, null)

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
            setOnClickListener { retry() }
        }

        return view
    }
}

/**
 * Tells our server that a page failed to load in the app (no crash-reporting SDK in v1): the URL, the kind of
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
