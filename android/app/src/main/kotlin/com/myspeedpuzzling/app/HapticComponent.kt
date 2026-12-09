package com.myspeedpuzzling.app

import android.os.Build
import android.view.HapticFeedbackConstants
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "haptic" (docs/features/mobile-apps/native-chrome.md WP17, web: assets/haptics.js): a haptic tap at
 * a moment that matters - a saved time (success), a scanner hit or miss, the stopwatch starting and stopping. Uses the
 * view's haptic feedback (no VIBRATE permission); CONFIRM / REJECT exist from Android 11.
 */
class HapticComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "feedback") return

        val kind = try {
            JSONObject(message.jsonData).optString("kind")
        } catch (e: JSONException) {
            return
        }

        delegate.destination.fragment.view?.performHapticFeedback(constantFor(kind))
    }

    private fun constantFor(kind: String): Int = when {
        Build.VERSION.SDK_INT >= Build.VERSION_CODES.R && kind == "success" -> HapticFeedbackConstants.CONFIRM
        Build.VERSION.SDK_INT >= Build.VERSION_CODES.R && (kind == "error" || kind == "warning") -> HapticFeedbackConstants.REJECT
        kind == "error" || kind == "warning" -> HapticFeedbackConstants.LONG_PRESS
        else -> HapticFeedbackConstants.KEYBOARD_TAP
    }
}
