package com.myspeedpuzzling.app

import android.util.Log
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "social-sign-in" (docs/features/mobile-apps/social-sign-in.md): the web page (Stimulus
 * native-social-sign-in) sends `start` with a provider and the challenge of the verifier cookie its WebView got from
 * the server; this builds the start URL on the app's own site, runs it in the Auth Tab and replies with the token, the
 * failure code or "cancelled". The page lets the server check the token against that WebView's verifier cookie.
 */
class SocialSignInComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "start") return

        val activity = delegate.destination.fragment.activity as? MainActivity

        val start = try {
            val data = JSONObject(message.jsonData)
            val provider = data.optString("provider")
            val challenge = data.optString("challenge")
            val returnPath = data.optString("returnPath").ifEmpty { null }
            // Validated here as a whole (the URL is built again from the same parts when the tab opens)
            SocialSignInUrls.startUrl(BuildConfig.BASE_URL, provider, challenge, returnPath)?.let {
                NativeSignIn.Start(
                    provider = provider,
                    challenge = challenge,
                    returnPath = returnPath,
                    // Only an explicit false is off: a page from before the field keeps today's fallback
                    schemeFallback = if (data.has("schemeFallback") && !data.isNull("schemeFallback")) data.optBoolean("schemeFallback", true) else null,
                    httpsHost = SocialSignInUrls.httpsCallbackHost(
                        requested = data.optString("callback").ifEmpty { null },
                        baseUrl = BuildConfig.BASE_URL,
                        authTabSupported = activity?.nativeSignIn?.let { it.authTabSupported() && !it.httpsUnavailableThisRun } == true
                    )
                )
            }
        } catch (e: JSONException) {
            Log.w(TAG, "Malformed start message", e)
            null
        }

        if (start == null || activity == null) {
            respond(SocialSignInUrls.Reply(error = "provider_error"))
            return
        }

        activity.nativeSignIn.start(start) { reply -> respond(reply) }
    }

    private fun respond(reply: SocialSignInUrls.Reply) {
        val json = JSONObject()
        reply.token?.let { json.put("token", it) }
        reply.error?.let { json.put("error", it) }
        if (reply.cancelled) json.put("cancelled", true)

        replyTo("start", json.toString())
    }

    private companion object {
        const val TAG = "SocialSignIn"
    }
}
