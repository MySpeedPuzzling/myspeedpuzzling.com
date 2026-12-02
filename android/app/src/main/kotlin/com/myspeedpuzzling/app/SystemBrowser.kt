package com.myspeedpuzzling.app

import android.app.Activity
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.util.Log
import android.webkit.CookieManager
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.turbo.visit.VisitProposal
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.destinations.HotwireDestination
import dev.hotwire.navigation.navigator.NavigatorConfiguration
import dev.hotwire.navigation.routing.Router
import java.net.HttpURLConnection
import java.net.URL
import org.json.JSONObject

/**
 * Downloads, print sheets and pages without Turbo open in the system browser (docs/features/mobile-apps/native-chrome.md
 * WP13): the path configuration marks them `open_externally`. On Android a download would otherwise become a visit
 * that ends on the error screen. The browser has no session of the app, so for anything but the app's own hand-off URLs
 * (`/native/browser/...`) the shell first asks the server for a one-time URL with the WebView's cookies
 * (`POST /native/browser-ticket`); if that fails, the URL itself opens.
 */
class SystemBrowserRouteDecisionHandler : Router.RouteDecisionHandler {
    override val name = "system-browser"

    override fun matches(proposal: VisitProposal, configuration: NavigatorConfiguration): Boolean =
        proposal.properties["open_externally"] == true &&
            Uri.parse(proposal.location).host == Uri.parse(configuration.startLocation).host

    override fun handle(proposal: VisitProposal, configuration: NavigatorConfiguration, activity: HotwireActivity): Router.Decision {
        SystemBrowser.open(activity, proposal.location)
        return Router.Decision.CANCEL
    }
}

/**
 * Bridge component "system-browser": its presence tells the site that this shell opens `open_externally` URLs in the
 * system browser (the site then shows e.g. "Open in browser for offline use"). It takes no messages.
 */
class SystemBrowserComponent(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}
}

object SystemBrowser {
    private const val TAG = "SystemBrowser"

    fun open(activity: Activity, location: String) {
        if (Uri.parse(location).path?.startsWith("/native/browser/") == true) {
            launch(activity, location)
            return
        }

        Thread {
            val target = ticketUrl(location) ?: location
            activity.runOnUiThread { launch(activity, target) }
        }.start()
    }

    /** The default browser itself - never this app, even once links open it (V1-PLAN WP16). */
    private fun launch(activity: Activity, location: String) {
        val intent = Intent(Intent.ACTION_VIEW, Uri.parse(location)).addCategory(Intent.CATEGORY_BROWSABLE)
        try {
            activity.startActivity(Intent(intent).apply {
                selector = Intent(Intent.ACTION_MAIN).addCategory(Intent.CATEGORY_APP_BROWSER)
            })
        } catch (e: ActivityNotFoundException) {
            try {
                activity.startActivity(intent)
            } catch (e: ActivityNotFoundException) {
                Log.w(TAG, "No browser", e)
            }
        }
    }

    private fun ticketUrl(location: String): String? = try {
        val connection = URL("${BuildConfig.BASE_URL}/native/browser-ticket").openConnection() as HttpURLConnection
        connection.requestMethod = "POST"
        connection.connectTimeout = 10_000
        connection.readTimeout = 10_000
        connection.instanceFollowRedirects = false
        connection.doOutput = true
        connection.setRequestProperty("Content-Type", "application/json")
        connection.setRequestProperty("X-MSP-Native", "1")
        connection.setRequestProperty("User-Agent", Hotwire.config.userAgent)
        CookieManager.getInstance().getCookie(BuildConfig.BASE_URL)?.let { connection.setRequestProperty("Cookie", it) }
        connection.outputStream.use { it.write(JSONObject().put("url", location).toString().toByteArray()) }

        val path = if (connection.responseCode == 200) {
            JSONObject(connection.inputStream.bufferedReader().use { it.readText() }).optString("url")
        } else {
            ""
        }
        connection.disconnect()

        if (path.startsWith("/") && !path.startsWith("//")) BuildConfig.BASE_URL.trimEnd('/') + path else null
    } catch (e: Exception) {
        Log.d(TAG, "No ticket", e)
        null
    }
}
