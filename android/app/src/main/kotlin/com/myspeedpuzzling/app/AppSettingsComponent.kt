package com.myspeedpuzzling.app

import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.provider.Settings
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination

/**
 * Bridge component "app-settings" (docs/features/mobile-apps/rc-fixes.md, web: barcode_scanner_controller.js
 * `openAppSettings`): opens this app's page in the system settings - where a camera refused with "Don't allow" is allowed
 * again. Takes no data and never opens anything else.
 */
class AppSettingsComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "open") return

        val activity = delegate.destination.fragment.activity ?: return
        val intent = Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", activity.packageName, null))
        try {
            activity.startActivity(intent)
        } catch (e: ActivityNotFoundException) {
            // No settings screen for apps (never seen): the page's message still says where to allow it
        }
    }

    companion object {
        const val NAME = "app-settings"
    }
}
