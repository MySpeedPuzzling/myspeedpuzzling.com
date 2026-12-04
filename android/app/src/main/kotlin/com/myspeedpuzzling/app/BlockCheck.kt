package com.myspeedpuzzling.app

import android.os.Handler
import android.os.Looper
import android.os.LocaleList
import android.os.SystemClock
import android.util.Log
import android.webkit.CookieManager
import dev.hotwire.core.config.Hotwire
import java.net.HttpURLConnection
import java.net.URI
import java.net.URL
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone
import java.util.concurrent.Executors

/**
 * "Blocked by the site's protection" (docs/features/mobile-apps/native-chrome.md): the site's edge sometimes answers a
 * page with its own response instead of the page - a refusal (403), a check a person can pass (an HTTP 200 page with a
 * Turnstile widget and no Turbo, which Hotwire reports as "Turbo not present") or a limit (429). Hotwire hands the shell
 * only the status code, so after such a failure the shell sends ONE extra request for the same page and reads what
 * answered it. Nothing here gets past the protection: the request is an ordinary one, blocked like any other.
 * Mirrors ios/MySpeedPuzzling/BlockCheck.swift.
 */
enum class BlockKind(val key: String) {
    /** A check a person passes once per network (the site's IP-bound check page): Verify opens it in a plain web view */
    CAPTCHA("captcha"),

    /** A check whose pass is a cookie of this app's web views (one cookie store per app): Verify as well */
    CHALLENGE("challenge"),

    /** The edge refuses this network for now */
    BANNED("banned"),

    /** The site's bot protection refuses this request */
    BLOCKED("blocked"),

    /** Too many requests from this network in a short time */
    LIMITED("limited");

    val canVerify: Boolean get() = this == CAPTCHA || this == CHALLENGE
}

/**
 * What answered the extra request. [reason] is the bot protection's own short reason (`X-Blocked-Reason`), passed on
 * verbatim to support - never interpreted; [ip] the public address the block page shows, when it shows one (no outside
 * service is ever asked).
 */
data class BlockReport(val kind: BlockKind, val reason: String?, val ip: String?, val status: Int)

object BlockClassifier {
    /** The header the edge's CrowdSec bouncer can name its remediation in (`ban` / `captcha`) */
    const val REMEDIATION_HEADER = "x-msp-remediation"

    /** The header the site's bot protection puts on every page it answers itself */
    const val REASON_HEADER = "x-blocked-reason"

    /**
     * Which failures are worth the extra request: a refusal (401/403) and a page that loaded without Turbo. A 429 is a
     * limit by itself ([limitReport]), and another request would only add to the count.
     */
    fun shouldProbe(statusCode: Int?, turboMissing: Boolean): Boolean =
        turboMissing || statusCode == 401 || statusCode == 403

    fun limitReport(statusCode: Int?): BlockReport? =
        if (statusCode == 429) BlockReport(BlockKind.LIMITED, null, null, 429) else null

    /** [headers] with lowercased names. Positive signals first (the headers each layer sends), the page's shape last. */
    fun classify(status: Int, headers: Map<String, String>, body: String): BlockReport? {
        val remediation = headers[REMEDIATION_HEADER]?.trim()?.lowercase()
        val reason = headers[REASON_HEADER]?.let(::sanitizedReason)
        val hasReason = headers.containsKey(REASON_HEADER)

        fun report(kind: BlockKind) = BlockReport(kind, reason, publicAddress(body), status)

        if (remediation == "ban") return report(BlockKind.BANNED)
        if (remediation == "captcha") return report(BlockKind.CAPTCHA)

        if (hasReason) {
            if (status == 429) return report(BlockKind.LIMITED)
            return if (hasTurnstileWidget(body)) report(BlockKind.CHALLENGE) else report(BlockKind.BLOCKED)
        }

        if (status == 429) return report(BlockKind.LIMITED)
        // The site's own pages (a real 403, a page whose script failed) are never a block
        if (isSitePage(body)) return null
        if (status == 200 && hasTurnstileWidget(body)) return report(BlockKind.CAPTCHA)
        // An HTML refusal that is neither the site's page nor the bot protection's: the edge's ban page
        if (status == 403 && looksLikeHtml(body)) return report(BlockKind.BANNED)

        return null
    }

    /** Every layout the apps visit carries this meta (NativeSnapshotCacheTest); no edge page does */
    fun isSitePage(body: String): Boolean = body.contains("name=\"turbo-cache-control\"")

    fun hasTurnstileWidget(body: String): Boolean = body.contains("cf-turnstile")

    fun looksLikeHtml(body: String): Boolean {
        val start = body.take(512).lowercase()
        return start.contains("<!doctype html") || start.contains("<html")
    }

    private val reasonPattern = Regex("^[A-Za-z0-9_.:-]{1,64}$")

    /** A short token, as the header is meant to be read by people - anything else is dropped */
    fun sanitizedReason(value: String): String? = value.trim().takeIf { reasonPattern.matches(it) }

    private val hiddenParts = listOf(
        Regex("<style[\\s\\S]*?</style>", RegexOption.IGNORE_CASE),
        Regex("<script[\\s\\S]*?</script>", RegexOption.IGNORE_CASE),
        Regex("<!--[\\s\\S]*?-->"),
        Regex("<[^>]*>"),
    )
    private val ipv4 = Regex("(?<![0-9.])(?:[0-9]{1,3}\\.){3}[0-9]{1,3}(?![0-9.])")
    private val ipv6Candidate = Regex("(?<![0-9A-Fa-f:])[0-9A-Fa-f:]{3,39}(?![0-9A-Fa-f:])")

    /** The address a block page prints for the visitor (the page's visible text only - no styles, scripts or tags) */
    fun publicAddress(body: String): String? {
        val text = hiddenParts.fold(body) { acc, pattern -> pattern.replace(acc, " ") }

        ipv4.find(text)?.value?.let { candidate ->
            if (candidate.split('.').all { (it.toIntOrNull() ?: 256) <= 255 }) return candidate
        }

        return ipv6Candidate.findAll(text).map { it.value }.firstOrNull(::isIpv6)?.lowercase()
    }

    fun isIpv6(value: String): Boolean {
        if (value.count { it == ':' } < 2) return false
        val halves = value.split("::")
        if (halves.size > 2) return false
        val groups = halves.map { half -> if (half.isEmpty()) emptyList() else half.split(':') }
        if (groups.flatten().any { it.isEmpty() || it.length > 4 || !it.all { c -> c.isDigit() || c.lowercaseChar() in 'a'..'f' } }) {
            return false
        }
        val count = groups.sumOf { it.size }
        return if (halves.size == 2) count < 8 else count == 8
    }

    /**
     * The page the extra request asks for: the failed page on our own site, without its query (a link's token stays out
     * of a second request); any other host → the site's root
     */
    fun probeUrl(location: String?, baseUrl: String): String {
        val base = runCatching { URI(baseUrl) }.getOrNull() ?: return baseUrl
        val page = location?.let { runCatching { URI(it) }.getOrNull() } ?: return baseUrl
        if (!page.host.equals(base.host, ignoreCase = true) || page.scheme != base.scheme || page.port != base.port) {
            return baseUrl
        }
        val path = page.rawPath?.takeIf { it.isNotEmpty() } ?: "/"
        val port = if (page.port == -1) "" else ":${page.port}"
        return "${page.scheme}://${page.host}$port$path"
    }

    /** "cs-CZ, en;q=0.9, …" - like the WebView's own header */
    fun acceptLanguage(tags: List<String>): String {
        if (tags.isEmpty()) return "en"
        return tags.take(5).mapIndexed { index, tag ->
            if (index == 0) tag else "$tag;q=${String.format(Locale.ROOT, "%.1f", maxOf(0.1, 1.0 - index * 0.1))}"
        }.joinToString(", ")
    }
}

/**
 * The extra request. Same identity as the app's other native requests (the visit-error beacon): the app's user agent
 * (`Hotwire.config.userAgent`), the WebView's cookies for the site, an HTML Accept and the device's languages - so it is
 * judged like the page load it repeats. GET (a check page answers only that), redirects not followed (a redirect came
 * from the site itself), 8 s per connect / read and a 10 s deadline in all on the main thread - a check that does not
 * answer is no block, and the screen falls back to the plain error. One per page at a time: tabs failing on the same
 * page share it, and a block found for a page is reused for 5 s - never for another page, so the site's own 403 on
 * another tab keeps its "Not available".
 */
object BlockProbe {
    private const val TIMEOUT_MS = 8_000
    private const val DEADLINE_MS = 10_000L

    private val executor = Executors.newCachedThreadPool()
    private val main = Handler(Looper.getMainLooper())
    private val waiting = mutableMapOf<String, MutableList<(BlockReport?) -> Unit>>()
    private val recent = mutableMapOf<String, Pair<BlockReport, Long>>()

    /** Calls back on the main thread: a report, or null when the failure was not a block (or the check failed / timed out) */
    fun check(location: String?, completion: (BlockReport?) -> Unit) {
        val url = BlockClassifier.probeUrl(location, BuildConfig.BASE_URL)

        recent[url]?.let { (report, at) ->
            if (SystemClock.elapsedRealtime() - at < 5_000) {
                completion(report)
                return
            }
        }

        val callbacks = waiting.getOrPut(url) { mutableListOf() }
        callbacks.add(completion)
        if (callbacks.size > 1) return

        // The way out, whatever happens to the request
        main.postDelayed({ finish(url, null) }, DEADLINE_MS)

        val cookies = runCatching { CookieManager.getInstance().getCookie(url) }.getOrNull()
        val userAgent = Hotwire.config.userAgent
        val languages = LocaleList.getDefault().toLanguageTags().split(',').filter { it.isNotBlank() }

        executor.execute {
            val report = try {
                request(url, cookies, userAgent, languages)
            } catch (e: Exception) {
                Log.d("BlockProbe", "Check failed", e)
                null
            }
            main.post { finish(url, report) }
        }
    }

    /** After Verify or a retry: the next failure is checked afresh */
    fun forget() {
        recent.clear()
    }

    /** Once per check: the first of the answer and the deadline wins, the other finds nobody waiting */
    private fun finish(url: String, report: BlockReport?) {
        val callbacks = waiting.remove(url) ?: return
        if (report != null) recent[url] = report to SystemClock.elapsedRealtime()
        callbacks.forEach { it(report) }
    }

    private fun request(url: String, cookies: String?, userAgent: String, languages: List<String>): BlockReport? {
        val connection = URL(url).openConnection() as HttpURLConnection
        try {
            connection.requestMethod = "GET"
            connection.instanceFollowRedirects = false
            connection.useCaches = false
            connection.connectTimeout = TIMEOUT_MS
            connection.readTimeout = TIMEOUT_MS
            connection.setRequestProperty("User-Agent", userAgent)
            connection.setRequestProperty("Accept", "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8")
            connection.setRequestProperty("Accept-Language", BlockClassifier.acceptLanguage(languages))
            if (!cookies.isNullOrBlank()) connection.setRequestProperty("Cookie", cookies)

            val status = connection.responseCode
            val headers = connection.headerFields
                .filterKeys { it != null }
                .mapKeys { (name, _) -> name.lowercase(Locale.ROOT) }
                .mapValues { (_, values) -> values.joinToString(", ") }
            val stream = if (status >= 400) connection.errorStream else connection.inputStream
            val started = SystemClock.elapsedRealtime()
            val body = stream?.use { input ->
                val bytes = ByteArray(524_288)
                var read = 0
                // A slow page is not read for ever: the answer's head is what tells a block anyway
                while (read < bytes.size && SystemClock.elapsedRealtime() - started < TIMEOUT_MS) {
                    val n = input.read(bytes, read, bytes.size - read)
                    if (n < 0) break
                    read += n
                }
                String(bytes, 0, read, Charsets.UTF_8)
            } ?: ""

            return BlockClassifier.classify(status, headers, body)
        } finally {
            connection.disconnect()
        }
    }
}

/**
 * The e-mail to support (Value\SupportContact::EMAIL on the server): a localized first line, then the details support
 * needs in plain English - nothing the player did not see or could not delete before sending.
 */
object SupportMail {
    const val ADDRESS = "support@myspeedpuzzling.com"

    fun details(report: BlockReport?, location: String?, platform: String, appVersion: String, now: Date): String {
        val lines = mutableListOf("App: $platform $appVersion")
        if (report != null) {
            lines += "Block: ${report.kind.key}"
            lines += "Status: ${report.status}"
            report.reason?.let { lines += "Reason: $it" }
            report.ip?.let { lines += "IP: $it" }
        }
        location?.let { runCatching { URI(it).rawPath }.getOrNull() }?.takeIf { it.isNotEmpty() }
            ?.let { lines += "Page: ${redactedPath(it)}" }
        val format = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.ROOT).apply { timeZone = TimeZone.getTimeZone("UTC") }
        lines += "Time: ${format.format(now)}"
        return lines.joinToString("\n")
    }

    private val markers = setOf("compete", "soutezit", "claim", "display")
    private val tokenLike = Regex("^[A-Za-z0-9_-]{20,}$")

    /**
     * Paths can carry secrets (a personal competition link, a claim link, a display link - the server's
     * OnlineTokenRedactor): every segment after `compete` / `soutezit` / `claim` / `display`, and any token-like segment
     * (20+ letters, digits, `_` or `-`), becomes "…". The extra request and Verify keep the real path.
     */
    fun redactedPath(path: String): String {
        var afterMarker = false
        return path.split('/').joinToString("/") { segment ->
            when {
                segment.isEmpty() -> segment
                afterMarker -> "…"
                segment.lowercase() in markers -> {
                    afterMarker = true
                    segment
                }
                tokenLike.matches(segment) -> "…"
                else -> segment
            }
        }
    }

    fun uri(subject: String, intro: String, details: String): String =
        "mailto:$ADDRESS?subject=${encode(subject)}&body=${encode("$intro\n\n$details\n")}"

    /** RFC 6068: everything but the unreserved characters percent-encoded (a space is %20, never "+") */
    fun encode(value: String): String {
        val out = StringBuilder()
        for (byte in value.toByteArray(Charsets.UTF_8)) {
            val c = byte.toInt() and 0xFF
            val ch = c.toChar()
            if (ch in 'A'..'Z' || ch in 'a'..'z' || ch in '0'..'9' || ch == '-' || ch == '.' || ch == '_' || ch == '~') {
                out.append(ch)
            } else {
                out.append('%').append("0123456789ABCDEF"[c shr 4]).append("0123456789ABCDEF"[c and 0xF])
            }
        }
        return out.toString()
    }
}

/** Verify's rules (VerifyDialog.kt) */
object VerifyPolicy {
    /** True once the check let the page through: the site's own layout (the meta every layout the apps visit has) */
    const val SITE_PAGE_SCRIPT = "document.querySelector('meta[name=\"turbo-cache-control\"]') !== null"

    /** Main-frame navigation stays on the site (scheme, host and port of the base URL) or about:blank */
    fun staysInside(url: String?, siteUrl: String): Boolean {
        if (url == null) return false
        if (url == "about:blank") return true
        val target = runCatching { URI(url) }.getOrNull() ?: return false
        val site = runCatching { URI(siteUrl) }.getOrNull() ?: return false
        return target.scheme.equals(site.scheme, ignoreCase = true) &&
            target.host.equals(site.host, ignoreCase = true) &&
            target.port == site.port
    }
}
