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

    private val providers = setOf("google", "microsoft", "apple", "facebook")
    private val challengePattern = Regex("^[A-Za-z0-9_-]{43}$")
    private val tokenPattern = Regex("^[a-f0-9]{64}$")
    private val errorPattern = Regex("^[a-z_]{1,40}$")

    fun startUrl(baseUrl: String, provider: String, challenge: String, returnPath: String?): String? {
        if (provider !in providers || !challengePattern.matches(challenge)) return null

        val query = StringBuilder("challenge=").append(challenge)
        // A path on this site only - the server validates it again (ReturnUrl) before it is ever used
        if (returnPath != null && returnPath.startsWith("/") && !returnPath.startsWith("//")) {
            query.append("&return=").append(URLEncoder.encode(returnPath, "UTF-8"))
        }

        return "${baseUrl.trimEnd('/')}/native/auth/$provider/start?$query"
    }

    /** What came back through the custom scheme, or null when the URI is not our sign-in callback at all. */
    fun replyFor(callbackUri: String): Reply? {
        if (!callbackUri.startsWith("$CALLBACK_SCHEME:")) return null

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
}
