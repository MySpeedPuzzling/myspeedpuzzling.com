package com.myspeedpuzzling.app

import java.net.URI
import java.net.URISyntaxException

/**
 * Links that open the app (App Links) and the home-screen quick actions (docs/features/mobile-apps/
 * links-and-quick-actions.md) - the pure parts, free of Android types for plain JVM tests.
 *
 * Which links reach the app is decided by the App Links filter in AndroidManifest.xml (the server's allow-list,
 * NativeAppLinks). MainActivity is exported, so any app can also send it a VIEW intent with any URL: a link is opened
 * only when it is on our link host and the path configuration names a tab for it (property `tab`) - any other link on our
 * host goes to the browser (MainActivity), anything else is ignored.
 */
object IncomingLinks {
    /** Matches NativeShortcutController on the server; never rename one (old builds keep sending it). */
    val shortcuts = listOf("add", "stopwatch", "scan", "search")

    /** The same path and query on the app's own site, or null when the link is not one of ours. */
    fun appUrl(link: String, linkHost: String, baseUrl: String): String? {
        val uri = try { URI(link) } catch (e: URISyntaxException) { return null }
        val base = try { URI(baseUrl) } catch (e: URISyntaxException) { return null }
        val host = uri.host?.lowercase() ?: return null
        val path = uri.rawPath ?: return null

        if (uri.scheme != "https") return null
        if (host != linkHost.lowercase() && host != base.host?.lowercase()) return null
        // Never the app's own machinery (the sign-in hand-off, tab start URLs) from outside
        if (!path.startsWith("/") || path.startsWith("/native/")) return null
        // A debug build opens production's links on its own site: never a link carrying a secret there (sign-in,
        // address confirmation, password reset, account deletion, a stopwatch's code - it would travel to another host, maybe over plain http)
        if (host != base.host?.lowercase() && carriesSecret(path)) return null

        val query = uri.rawQuery?.let { "?$it" } ?: ""
        return baseUrl.trimEnd('/') + path + query
    }

    /** The links whose URL is the secret itself: the e-mailed ones, a shared stopwatch's code (NativeAppLinks::ROUTES on the server) */
    fun carriesSecret(path: String): Boolean =
        path.startsWith("/login-link/") || path == "/verify-email" || path.startsWith("/password-reset/") ||
            path.startsWith("/delete-account/") || path.startsWith("/s/")

    fun shortcutUrl(name: String, baseUrl: String): String? =
        if (name in shortcuts) "${baseUrl.trimEnd('/')}/native/shortcut/$name" else null
}
