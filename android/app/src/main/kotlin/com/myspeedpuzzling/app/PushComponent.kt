package com.myspeedpuzzling.app

import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONObject

/**
 * Bridge component "push" (docs/features/mobile-apps/push-notifications.md): the page asks where the permission stands
 * (`status`), asks for it on a tap (`request`) or opens the app's notification settings (`settings`). The reply carries
 * the FCM token; the page registers it with the server under the signed-in player's session.
 */
class PushComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        val activity = delegate.destination.fragment.activity as? MainActivity ?: return

        when (message.event) {
            "status" -> answer(activity, "status")
            "request" -> activity.pushPermission.request { answer(activity, "request") }
            "settings" -> activity.startActivity(PushNotifications.settingsIntent(activity))
        }
    }

    private fun answer(activity: MainActivity, event: String) {
        val permission = PushNotifications.permission(activity)
        val json = JSONObject()
            .put("permission", permission)
            .put("environment", "production")
            .put("installationId", PushNotifications.installationId(activity))
            .put("appVersion", BuildConfig.VERSION_NAME)

        if (permission != "granted") {
            PushNotifications.forgetToken()
            replyTo(event, json.toString())
            return
        }

        PushNotifications.token { token ->
            token?.let { json.put("token", it) }
            replyTo(event, json.toString())
        }
    }
}
