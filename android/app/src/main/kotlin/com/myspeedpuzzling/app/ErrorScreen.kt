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
import android.view.ViewGroup
import android.widget.Button
import android.widget.ImageView
import android.widget.TextView
import androidx.lifecycle.findViewTreeLifecycleOwner
import androidx.lifecycle.lifecycleScope
import androidx.appcompat.app.AlertDialog
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.turbo.errors.HttpError
import dev.hotwire.core.turbo.errors.LoadError
import dev.hotwire.core.turbo.errors.VisitError
import dev.hotwire.core.turbo.errors.WebError
import java.net.HttpURLConnection
import java.net.URL
import java.util.Date
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONObject

/**
 * What went wrong when a page did not load, in the words the player sees (docs/features/mobile-apps/native-chrome.md,
 * V1-PLAN WP12) - instead of Hotwire's English "Error loading page" with the technical description. Also the `kind`
 * the visit-error beacon reports. Mirrors ios/MySpeedPuzzling/ErrorScreen.swift.
 */
enum class ErrorKind(val key: String) {
    OFFLINE("offline"), TIMEOUT("timeout"), NOT_FOUND("not_found"), FORBIDDEN("forbidden"), SERVER("server"), GENERIC("generic"),

    /** Our server was there and the page took too long (the website's native_visit_limit.js, [SLOW_STATUS]) */
    SLOW("slow");

    companion object {
        /** Nobody's real answer: the page gives a visit up with it after 12 s, and Hotwire asks for nothing again */
        const val SLOW_STATUS = 599

        fun of(statusCode: Int?, isTimeout: Boolean, isNetwork: Boolean): ErrorKind = when {
            isTimeout -> TIMEOUT
            isNetwork -> OFFLINE
            // A Turbo visit whose request got no answer at all (Turbo's status 0, which Hotwire Android 1.4.1 passes on
            // as -1 after its own check for a cross-origin redirect - a tap after the phone went offline); iOS shows it
            // as offline too (ErrorScreen.swift, error code 0)
            statusCode != null && statusCode <= 0 -> OFFLINE
            statusCode == 404 || statusCode == 410 -> NOT_FOUND
            statusCode == 401 || statusCode == 403 -> FORBIDDEN
            statusCode == SLOW_STATUS -> SLOW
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
     * The error view of MspWebFragment / MspWebBottomSheetFragment; "Try again" runs the [host]'s retry. [location] is the page
     * that failed: a refusal or a page without Turbo may be the site's protection answering instead of the page, which
     * one extra request tells (BlockCheck.kt) - the view shows a spinner meanwhile. A 429 is a limit by itself. When
     * nothing answered at all, the view finds out why and says it (LoadReason.kt).
     */
    @SuppressLint("InflateParams")
    fun create(inflater: LayoutInflater, error: VisitError, location: String?, host: ErrorScreenHost): View {
        val retry = host.retry
        val view = inflater.inflate(R.layout.msp_error, null)
        val statusCode = (error as? HttpError)?.statusCode
        val limit = BlockClassifier.limitReport(statusCode)
        var lookAgain = {}
        host.onTry { showLoading(view, inflater, host) { lookAgain() } }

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
            // The reason is known already. Never loaded again by itself: the server is slow as it is, the player decides
            location != null && ErrorKind.of(error) == ErrorKind.SLOW -> showReason(view, LoadReason.PAGE, location) {
                LoadAutoRetry.triedByHand(location, ErrorKind.SLOW)
                retry()
            }
            location != null && ConnectionReturn.retries(ErrorKind.of(error)) -> lookAgain = findReason(view, location, host)
            else -> showPlain(view, error, retry)
        }

        return view
    }

    /**
     * A try runs: the loading logo instead of the error, as on any blank screen - Hotwire leaves the error view up until
     * the page is there, and "Try again" looked dead. Pulled down, the system's spinner says it already. A try that never
     * reports back (LostTry) gives the error screen back, and [lookAgain] goes on looking for the reason.
     */
    private fun showLoading(view: View, inflater: LayoutInflater, host: ErrorScreenHost, lookAgain: () -> Unit) {
        val root = view as ViewGroup
        if (root.childCount > 1) return
        val scope = view.findViewTreeLifecycleOwner()?.lifecycleScope ?: return
        val pulled = generateSequence(view.parent) { it.parent }.any { (it as? SwipeRefreshLayout)?.isRefreshing == true }
        val error = view.findViewById<View>(R.id.msp_error_scroll)
        val loading = if (pulled) View(view.context) else PageLoading.progressView(inflater, host.inSheet)
        if (!pulled) error.visibility = View.INVISIBLE
        root.addView(loading, if (pulled) 0 else ViewGroup.LayoutParams.MATCH_PARENT, if (pulled) 0 else ViewGroup.LayoutParams.MATCH_PARENT)
        scope.launch {
            val lost = LostTry()
            do {
                delay(1_000)
                if (!view.isAttachedToWindow) return@launch
            } while (!lost.tick(host.isShown(), host.isLimited()))
            root.removeView(loading)
            error.visibility = View.VISIBLE
            host.tryIsLost()
            lookAgain()
        }
    }

    /** "Finding out why…", then the reason, as long as the view is on the screen */
    private fun findReason(view: View, location: String, host: ErrorScreenHost): () -> Unit {
        var shown: LoadReason? = null
        val content = view.findViewById<View>(R.id.msp_error_content)
        showReason(view, null, location, host.retry)
        // Hidden at first: a server that answers at once loads the page again by itself, no text flashes by before that
        var job: Job? = null
        val look: () -> Unit = {
            val scope = view.findViewTreeLifecycleOwner()?.lifecycleScope
            content.alpha = if (shown == null && scope != null) 0f else 1f
            job?.cancel()
            job = scope?.launch {
                launch {
                    delay(FINDING_DELAY_MS)
                    content.alpha = 1f
                }
                LoadReasonWatch(view.context, location, host) { reason ->
                    if (reason != shown) {
                        shown = reason
                        showReason(view, reason, location, host.retry)
                        content.alpha = 1f
                    }
                }.run()
            }
        }
        view.addOnAttachStateChangeListener(object : View.OnAttachStateChangeListener {
            override fun onViewAttachedToWindow(v: View) = look()

            override fun onViewDetachedFromWindow(v: View) {
                job?.cancel()
            }
        })
        return look
    }

    private const val FINDING_DELAY_MS = 600L

    /** What happened as far as the app can tell, what helps, and always a way to try again */
    private fun showReason(view: View, reason: LoadReason?, location: String, retry: () -> Unit) {
        view.findViewById<View>(R.id.msp_error_progress).visibility = if (reason == null) View.VISIBLE else View.GONE
        view.findViewById<ImageView>(R.id.msp_error_icon).apply {
            visibility = if (reason == null) View.GONE else View.VISIBLE
            reason?.let { setImageResource(it.icon) }
        }
        view.findViewById<TextView>(R.id.msp_error_title).apply {
            // Said without moving TalkBack away from Try again
            accessibilityLiveRegion = View.ACCESSIBILITY_LIVE_REGION_POLITE
            setText(reason?.title ?: R.string.msp_reason_finding_title)
        }
        view.findViewById<TextView>(R.id.msp_error_message).setText(reason?.message ?: R.string.msp_reason_finding_message)
        view.findViewById<Button>(R.id.msp_error_retry).setOnClickListener { retryAfresh(retry) }
        view.findViewById<Button>(R.id.msp_error_support).apply {
            visibility = if (reason == LoadReason.PAGE) View.VISIBLE else View.GONE
            setOnClickListener {
                mail(view.context, null, location, R.string.msp_reason_mail_subject, R.string.msp_reason_mail_intro)
            }
        }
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
                ErrorKind.SLOW -> R.string.msp_reason_page_title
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
                ErrorKind.SLOW -> R.string.msp_reason_page_message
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

    private fun contactSupport(context: Context, report: BlockReport, location: String?) =
        mail(context, report, location, R.string.msp_blocked_mail_subject, R.string.msp_blocked_mail_intro)

    private fun mail(context: Context, report: BlockReport?, location: String?, subject: Int, intro: Int) {
        val details = SupportMail.details(
            report, location, "Android", "${BuildConfig.VERSION_NAME} (${BuildConfig.VERSION_CODE})", Date()
        )
        val uri = SupportMail.uri(
            context.getString(subject),
            context.getString(intro),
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
                .getButton(AlertDialog.BUTTON_POSITIVE)?.setTextColor(Palette.color(context, R.attr.mspBarTint))
        }
    }
}

/**
 * Tells our server that a page failed to load in the app (the crash report only gets a breadcrumb, ShellTrail): the URL, the kind of
 * failure, the HTTP status, the app version (in the user agent). Fire and forget; offline it cannot arrive, and a slow
 * server the page has reported itself (native_visit_limit.js, kind `slow_server`).
 */
object VisitErrorBeacon {
    fun send(location: String, error: VisitError) {
        val kind = ErrorKind.of(error)
        if (kind == ErrorKind.OFFLINE || kind == ErrorKind.SLOW) return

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
