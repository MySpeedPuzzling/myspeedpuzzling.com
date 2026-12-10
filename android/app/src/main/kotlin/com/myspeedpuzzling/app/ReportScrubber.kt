package com.myspeedpuzzling.app

/**
 * The one sanitizer for everything that leaves the app in a crash report (docs/features/mobile-apps/crash-reporting.md
 * "One sanitizer"): breadcrumbs and events go through it in CrashReporting's beforeBreadcrumb / beforeSend, and the
 * shell's own breadcrumbs are built from it (ShellTrail). Pure Kotlin - no android.net.Uri - so the JVM tests run it for
 * real (ReportScrubberTest).
 *
 * A URL or path becomes its **path template**: no scheme, no host, no query, no fragment, and only segments of a known
 * harmless shape survive (lowercase words joined by `-` / `_`, e.g. `en`, `puzzle`, `native`, `browser`); anything else
 * - UUIDs, numbers, tokens, tickets, codes, e-mail addresses, mixed case - becomes `:id`. In free text (messages,
 * exception values, tags) every URL and path is replaced by its template, and e-mail addresses, UUIDs, long tokens, long
 * numbers and `secret-ish=value` pairs are cut out as well. Idempotent: a scrubbed text scrubs to itself.
 *
 * Known limit: a word-shaped segment survives (a public slug such as `/en/brand/ravensburger`) - the shape cannot tell a
 * slug from a letters-only code. No route of the site puts a letters-only secret into a path (tokens are hex, Base58 or
 * base64url - digits or upper case), and every secret in a query string goes with the query.
 */
object ReportScrubber {
    const val ID = ":id"
    const val EMAIL = "[email]"
    private const val SCRUBBED = "[scrubbed]"

    // Lowercase words joined by - or _: `en`, `puzzle`, `path-configuration`, `native_auth`
    private val SAFE_SEGMENT = Regex("^[a-z]+(?:[-_][a-z]+)*$")

    // A single word longer than this is more likely a letters-only token than a path word
    private const val MAX_PLAIN_WORD = 24

    // A slug with hyphens longer than this is cut too
    private const val MAX_SEGMENT = 60

    private val SCHEME = Regex("^[A-Za-z][A-Za-z0-9+.\\-]*:")

    // A URL with a scheme: https://…, com.myspeedpuzzling.app:/native-auth?token=…, file:///…
    private val URL = Regex("""\b[A-Za-z][A-Za-z0-9+.\-]*:/{1,3}[^\s"'<>(){}\[\],]*""")

    // A bare path: a "/" at the start of the text or after a space, quote or one of = ( [ , : ; | < >
    private val PATH = Regex("""(?<![^\s"'=(\[,:;|<>])/[^\s"'<>(){}\[\],|;]*""")

    // A host without a scheme followed by a path: `myspeedpuzzling.com/en/reset/…`, `www.example.org/x?y`
    private val HOST_PATH = Regex("""(?i)\b(?:[a-z0-9-]+\.)+[a-z]{2,}(?=/)""")

    // A percent-encoded URL (`https%3A%2F%2F…`) or path (`%2Fen%2F…`): it cannot be read safely, so it goes whole
    private val ENCODED = Regex("""(?i)(?:[a-z][a-z0-9+.\-]*%3A)?(?:%2F)+[^\s"'<>(){}\[\],|;]*""")

    private val EMAIL_ADDRESS = Regex("""[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,}""")
    private val UUID = Regex("""(?i)\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b""")

    // token=…, ticket=…, return=…, a push token, a password: the value goes, whatever it looks like
    // (except a short whole number: `errorCode=-6`, `Code=-1001` are error codes; a 6+ digit sign-in code still goes)
    private val SECRET_PAIR = Regex("""(?i)\b([a-z0-9_\-]*(?:token|ticket|secret|pass|pwd|sig|otp|pin|code|key|auth|session|email|mail|return|verifier|nonce|challenge|state|hash)[a-z0-9_\-]*)=(?!-?[0-9]{1,5}(?![^\s&"'<>,;]))([^\s&"'<>,;]+)""")

    // A run of 20+ token characters with a digit in it (FCM push tokens `<11 chars>:<140 chars>`, tickets, hashes)
    private val LONG_TOKEN = Regex("""[A-Za-z0-9_\-:]{20,}""")
    private val LONG_NUMBER = Regex("""(?<![A-Za-z0-9])\d{6,}(?![A-Za-z0-9])""")

    /** The path template of a URL or path: `https://myspeedpuzzling.com/en/puzzle/<uuid>?x=1#y` → `/en/puzzle/:id` */
    fun pathTemplate(location: String?): String {
        if (location.isNullOrBlank()) return ""
        return try {
            var rest = location.trim().substringBefore('#').substringBefore('?')
            SCHEME.find(rest)?.let { scheme ->
                rest = rest.substring(scheme.value.length)
                if (rest.startsWith("//")) {
                    // The authority (host, port, user info) goes
                    val afterAuthority = rest.substring(2)
                    val slash = afterAuthority.indexOf('/')
                    rest = if (slash < 0) "/" else afterAuthority.substring(slash)
                }
            }
            if (!rest.startsWith("/")) rest = "/$rest"
            rest.split('/').drop(1).joinToString(separator = "/", prefix = "/") { segment(it) }
        } catch (e: Exception) {
            SCRUBBED
        }
    }

    private fun segment(raw: String): String = when {
        raw.isEmpty() -> ""
        !SAFE_SEGMENT.matches(raw) -> ID
        raw.length > MAX_SEGMENT -> ID
        raw.length > MAX_PLAIN_WORD && !raw.contains('-') && !raw.contains('_') -> ID
        else -> raw
    }

    /** Free text (a message, an exception value, a tag): every URL / path to its template, personal bits cut out */
    fun scrub(text: String?): String? {
        if (text.isNullOrEmpty()) return text
        return try {
            var s = EMAIL_ADDRESS.replace(text, EMAIL)
            s = SECRET_PAIR.replace(s) { "${it.groupValues[1]}=$ID" }
            s = ENCODED.replace(s, ID)
            s = URL.replace(s) { pathTemplate(it.value) }
            s = HOST_PATH.replace(s, "")
            s = PATH.replace(s) { pathTemplate(it.value) }
            s = UUID.replace(s, ID)
            s = LONG_TOKEN.replace(s) { match -> if (match.value.any { it.isDigit() }) ID else match.value }
            LONG_NUMBER.replace(s, ID)
        } catch (e: Exception) {
            SCRUBBED
        }
    }

    /** A value of breadcrumb data, extras or a context: strings scrubbed, maps and lists walked, numbers and flags kept */
    fun scrubValue(value: Any?): Any? = when (value) {
        null -> null
        is String -> scrub(value)
        is Number, is Boolean -> value
        is Map<*, *> -> value.entries.associate { (k, v) -> (scrub(k.toString()) ?: "") to scrubValue(v) }
        is Iterable<*> -> value.map { scrubValue(it) }
        is Array<*> -> value.map { scrubValue(it) }
        // Anything else is reported by its text, which is scrubbed like a string
        else -> scrub(value.toString())
    }
}
