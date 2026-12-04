package com.myspeedpuzzling.app

import java.net.URLDecoder
import java.net.URLEncoder

/**
 * The pure parts of the apps' social sign-in (docs/features/mobile-apps/social-sign-in.md), kept free of Android types
 * so they run in plain JVM unit tests: the start URL is built here from validated parts only - the shell never opens a
 * URL the web page hands it - and only a well-formed token or failure code from the custom scheme is passed on.
 */
object SocialSignInUrls {
    /** Matches NativeAuthBinding::CALLBACK_SCHEME on the server and the intent filter in AndroidManifest.xml. */
    const val CALLBACK_SCHEME = "com.myspeedpuzzling.app"

    /** The claimed https callback (NativeAuthCallback::HTTPS_PATH on the server), caught by the Auth Tab. */
    const val HTTPS_CALLBACK_PATH = "/native/auth/callback"

    private val providers = setOf("google", "microsoft", "apple", "facebook")
    private val challengePattern = Regex("^[A-Za-z0-9_-]{43}$")
    private val tokenPattern = Regex("^[a-f0-9]{64}$")
    private val errorPattern = Regex("^[a-z_]{1,40}$")

    /**
     * The host for the claimed https callback when the page asked for it (`callback: "https"`, the server's switch), the
     * site is https and the browser has Auth Tab (only the Auth Tab catches an https redirect for us) - else null: the
     * custom scheme, which the server guards with its confirmation page.
     */
    fun httpsCallbackHost(requested: String?, baseUrl: String, authTabSupported: Boolean): String? {
        if (requested != "https" || !authTabSupported) return null
        val uri = try { java.net.URI(baseUrl) } catch (e: java.net.URISyntaxException) { return null }
        return if (uri.scheme == "https" && !uri.host.isNullOrEmpty()) uri.host else null
    }

    fun startUrl(baseUrl: String, provider: String, challenge: String, returnPath: String?, httpsCallback: Boolean = false): String? {
        if (provider !in providers || !challengePattern.matches(challenge)) return null

        val query = StringBuilder("challenge=").append(challenge)
        // A path on this site only - the server validates it again (ReturnUrl) before it is ever used
        if (returnPath != null && returnPath.startsWith("/") && !returnPath.startsWith("//")) {
            query.append("&return=").append(URLEncoder.encode(returnPath, "UTF-8"))
        }
        // The server answers with the https callback from then on (NativeAuthCallback)
        if (httpsCallback) query.append("&callback=https")

        return "${baseUrl.trimEnd('/')}/native/auth/$provider/start?$query"
    }

    /**
     * What came back through the custom scheme or the claimed https callback on [httpsHost], or null when the URI is not
     * our sign-in callback at all.
     */
    fun replyFor(callbackUri: String, httpsHost: String? = null): Reply? {
        val isScheme = callbackUri.startsWith("$CALLBACK_SCHEME:")
        val isHttps = httpsHost != null &&
            (callbackUri == "https://$httpsHost$HTTPS_CALLBACK_PATH" || callbackUri.startsWith("https://$httpsHost$HTTPS_CALLBACK_PATH?"))
        if (!isScheme && !isHttps) return null

        val query = callbackUri.substringAfter('?', "")
        val parameters = try {
            query.split('&')
                .filter { it.contains('=') }
                .associate { URLDecoder.decode(it.substringBefore('='), "UTF-8") to URLDecoder.decode(it.substringAfter('='), "UTF-8") }
        } catch (e: IllegalArgumentException) {
            // A broken escape ("%", "%zz") from a crafted link must never crash the app: it is no sign-in result
            return Reply(error = "provider_error")
        }

        parameters["token"]?.let { if (tokenPattern.matches(it)) return Reply(token = it) }
        parameters["error"]?.let { if (errorPattern.matches(it)) return Reply(error = it) }

        return Reply(error = "provider_error")
    }

    data class Reply(val token: String? = null, val error: String? = null, val cancelled: Boolean = false)

    /**
     * Whether an https attempt that did not come back (cancelled, or Chrome could not verify the site) may go on with
     * the custom scheme (R3-2, Night 2026-12-04, social-sign-in.md "Callback policy"): only where the server still
     * accepts it - `begin`'s `schemeFallback` (passed in `start`), true or missing (a page from before the field). With
     * it off the scheme ends on the server's "update the app" page, so a cancel stays a cancel and the next tap tries
     * https again.
     */
    fun schemeFallbackAllowed(schemeFallback: Boolean?): Boolean = schemeFallback != false

    /** Whether this reply switches the rest of the app run to the custom scheme (NativeSignIn.httpsUnavailableThisRun) */
    fun latchesScheme(reply: Reply, wasHttps: Boolean, schemeFallback: Boolean?): Boolean =
        reply.cancelled && wasHttps && schemeFallbackAllowed(schemeFallback)
}
