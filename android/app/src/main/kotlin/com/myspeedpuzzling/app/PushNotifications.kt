package com.myspeedpuzzling.app

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.provider.Settings
import androidx.activity.result.contract.ActivityResultContracts
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.google.firebase.FirebaseApp
import com.google.firebase.messaging.FirebaseMessaging
import java.util.UUID

/**
 * Push notifications (docs/features/mobile-apps/push-notifications.md): FCM token, the OS permission (Android 13+), one
 * notification channel per category and what a tap opens. Asked for by the page through the `push` bridge component
 * (PushComponent) - never at launch.
 */
object PushNotifications {
    /** The categories the server sends (PushCategory), each its own channel the player can silence in the OS too */
    val categories = listOf("messages", "marketplace", "together", "events", "catalogue", "followed")


    const val EXTRA_PATH = "path"
    const val EXTRA_TAB = "tab"

    private const val PREFERENCES = "msp_push"
    private const val INSTALLATION_ID = "installation_id"

    /** The app was built with a Firebase config (android/app/google-services.json) - else it does not offer `push` */
    fun isAvailable(context: Context): Boolean = FirebaseApp.getApps(context).isNotEmpty()

    fun installationId(context: Context): String {
        val preferences = context.getSharedPreferences(PREFERENCES, Context.MODE_PRIVATE)
        preferences.getString(INSTALLATION_ID, null)?.let { return it }
        val id = UUID.randomUUID().toString()
        preferences.edit().putString(INSTALLATION_ID, id).apply()
        return id
    }

    fun permission(context: Context): String {
        if (NotificationManagerCompat.from(context).areNotificationsEnabled()) return "granted"
        // Below 13 there is no prompt - off means the player switched it off in the settings
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return "denied"
        val activity = context as? MainActivity
        return if (activity != null && activity.pushPermission.wasAsked()) "denied" else "undetermined"
    }

    /** Only once the player turned notifications on: auto-init is off in the manifest until then */
    fun token(onToken: (String?) -> Unit) {
        val messaging = FirebaseMessaging.getInstance()
        messaging.isAutoInitEnabled = true
        messaging.token.addOnCompleteListener { task ->
            onToken(if (task.isSuccessful) task.result else null)
        }
    }

    /** Notifications are off for the app (an opt-out in the OS): the token goes, Google stops knowing this phone */
    fun forgetToken() {
        val messaging = FirebaseMessaging.getInstance()
        if (!messaging.isAutoInitEnabled) return
        messaging.isAutoInitEnabled = false
        messaging.deleteToken()
    }

    fun settingsIntent(context: Context): Intent =
        Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, context.packageName)

    /**
     * How loud each category is (R2-11, Night 2026-12-04, push-notifications.md "Channels"): a heads-up with sound only
     * for what a person sends the player directly (chat, partner / pair / team requests); marketplace and events sound
     * without popping up; catalogue news and followed players' times arrive silently.
     */
    fun importance(category: String): Int = when (category) {
        "messages", "together" -> NotificationManager.IMPORTANCE_HIGH
        "marketplace", "events" -> NotificationManager.IMPORTANCE_DEFAULT
        else -> NotificationManager.IMPORTANCE_LOW
    }

    /**
     * Created at every app start. The ids stay the category names: the server names the channel in every FCM message
     * (FcmClient, `channel_id`) and the system shows a background push in it - an unknown id would land in the
     * manifest's default channel. An existing channel takes a new name and description, and a LOWER importance too as
     * long as the player has not changed that channel's settings (Android keeps a player's own choice), so phones that
     * got the earlier all-HIGH channels are quietened by this build without new ids.
     */
    fun createChannels(context: Context) {
        val manager = context.getSystemService(NotificationManager::class.java) ?: return
        val names = mapOf(
            "messages" to (R.string.push_channel_messages to R.string.push_channel_messages_description),
            "marketplace" to (R.string.push_channel_marketplace to R.string.push_channel_marketplace_description),
            "together" to (R.string.push_channel_together to R.string.push_channel_together_description),
            "events" to (R.string.push_channel_events to R.string.push_channel_events_description),
            "catalogue" to (R.string.push_channel_catalogue to R.string.push_channel_catalogue_description),
            "followed" to (R.string.push_channel_followed to R.string.push_channel_followed_description),
        )
        manager.createNotificationChannels(categories.map { category ->
            val (name, description) = names.getValue(category)
            NotificationChannel(category, context.getString(name), importance(category)).apply {
                this.description = context.getString(description)
            }
        })
    }

    /** Only a path on our own site - never a URL a payload hands us */
    fun safePath(path: String?): String? =
        path?.takeIf { it.startsWith("/") && !it.startsWith("//") && !it.contains('\\') && it.length < 2048 }
}

/**
 * The Android 13+ permission prompt; its launcher must exist before the activity starts (like NativeSignIn's).
 */
class PushPermission(private val activity: MainActivity) {
    private var pending: ((Boolean) -> Unit)? = null

    private val launcher = activity.registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        activity.getSharedPreferences("msp_push", Context.MODE_PRIVATE).edit().putBoolean("asked", true).apply()
        pending?.invoke(granted)
        pending = null
    }

    fun wasAsked(): Boolean =
        activity.getSharedPreferences("msp_push", Context.MODE_PRIVATE).getBoolean("asked", false)

    fun request(onResult: (Boolean) -> Unit) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
            ContextCompat.checkSelfPermission(activity, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED
        ) {
            onResult(NotificationManagerCompat.from(activity).areNotificationsEnabled())
            return
        }
        pending = onResult
        launcher.launch(Manifest.permission.POST_NOTIFICATIONS)
    }
}
