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
    val categories = listOf("messages", "marketplace", "together", "events", "catalogue", "followed", "reactions", "comments", "faster", "questions")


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
     * without popping up, and so do comments on your results and puzzle questions (asked of you, answers to yours -
     * someone wrote to the player, like a comment); catalogue news, followed players' times, applause and
     * "faster than you" arrive silently.
     */
    fun importance(category: String): Int = when (category) {
        "messages", "together" -> NotificationManager.IMPORTANCE_HIGH
        "marketplace", "events", "comments", "questions" -> NotificationManager.IMPORTANCE_DEFAULT
        else -> NotificationManager.IMPORTANCE_LOW
    }

    /**
     * Created at every app start and when the language changes (AppLanguage). The ids stay the category names: the server names the channel in every FCM message
     * (FcmClient, `channel_id`) and the system shows a background push in it - an unknown id would land in the
     * manifest's default channel. An existing channel takes a new name and description, and a LOWER importance too as
     * long as the player has not changed that channel's settings (Android keeps a player's own choice), so phones that
     * got the earlier all-HIGH channels are quietened by this build without new ids.
     */
    fun createChannels(appContext: Context) {
        val context = AppLanguage.context(appContext)
        val manager = context.getSystemService(NotificationManager::class.java) ?: return
        val names = mapOf(
            "messages" to (R.string.push_channel_messages to R.string.push_channel_messages_description),
            "marketplace" to (R.string.push_channel_marketplace to R.string.push_channel_marketplace_description),
            "together" to (R.string.push_channel_together to R.string.push_channel_together_description),
            "events" to (R.string.push_channel_events to R.string.push_channel_events_description),
            "catalogue" to (R.string.push_channel_catalogue to R.string.push_channel_catalogue_description),
            "followed" to (R.string.push_channel_followed to R.string.push_channel_followed_description),
            // Applause, comments and "faster" (Home feed phases 3-4): without their own channels they fell into the
            // manifest's default "messages" channel - heads-up and silenced only together with chat
            "reactions" to (R.string.push_channel_reactions to R.string.push_channel_reactions_description),
            "comments" to (R.string.push_channel_comments to R.string.push_channel_comments_description),
            "faster" to (R.string.push_channel_faster to R.string.push_channel_faster_description),
            // Puzzle questions (Home feed phase 5): questions about a puzzle you solved and answers to yours
            "questions" to (R.string.push_channel_questions to R.string.push_channel_questions_description),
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

    /** The tap's action (FcmClient's click_action) and the non-exported alias it arrives through (AndroidManifest.xml) */
    const val ACTION_OPEN = "com.myspeedpuzzling.app.OPEN_PUSH"
    const val OPEN_ALIAS = "com.myspeedpuzzling.app.PushOpen"

    /** Never opened from a push, whatever the payload says: sign-out, sign-in links and the shell's own endpoints */
    private val neverOpened = setOf("logout", "app-logout", "login-link", "native")

    /**
     * The path a tapped push opens (R3-6): only from an intent that came through our non-exported alias ([arrivedVia] =
     * the intent's component class - another app can start MainActivity itself, never the alias), only a path on our
     * site, and never one under [neverOpened] - checked on the decoded path with `.` / `..` resolved, so an encoded or
     * dotted `/en/../logout` is caught too.
     */
    fun openablePath(arrivedVia: String?, path: String?): String? {
        if (arrivedVia != OPEN_ALIAS) return null
        val safe = safePath(path) ?: return null
        val segments = decodedSegments(safe) ?: return null
        if (segments.any { it in neverOpened }) return null
        return safe
    }

    /**
     * A chat push about the conversation the player is reading (R2-10, Night 2026-12-04): the page shows the message
     * live (Mercure), so no notification drops over it. Matched by the conversation's id in the thread
     * (`conversation-<id>`, PushComposer) - the page may be in another language than the push - else by the same path
     * (a conversation request). Only `messages`; [frontLocation] = the page in front of a resumed app (FrontPage).
     */
    fun isOnScreen(category: String, thread: String?, path: String?, frontLocation: String?): Boolean {
        if (category != "messages" || frontLocation == null) return false
        val frontPath = try {
            java.net.URI(frontLocation).rawPath
        } catch (e: java.net.URISyntaxException) {
            null
        } ?: return false
        val front = decodedSegments(frontPath) ?: return false

        val conversation = thread?.takeIf { it.startsWith(CONVERSATION_THREAD) }?.removePrefix(CONVERSATION_THREAD)?.lowercase()
        if (!conversation.isNullOrEmpty()) return conversation in front
        val pushed = safePath(path)?.let { decodedSegments(it) } ?: return false
        return pushed == front
    }

    private const val CONVERSATION_THREAD = "conversation-"

    /** The path's segments, percent-decoded, lower-cased, with `.` and `..` resolved; null when it does not decode */
    fun decodedSegments(path: String): List<String>? {
        val raw = path.substringBefore('#').substringBefore('?')
        val decoded = try {
            java.net.URLDecoder.decode(raw.replace("+", "%2B"), "UTF-8")
        } catch (e: IllegalArgumentException) {
            return null
        }
        if (decoded.contains('\\')) return null
        val segments = ArrayDeque<String>()
        decoded.lowercase().split('/').forEach { segment ->
            when (segment) {
                "", "." -> Unit
                ".." -> segments.removeLastOrNull()
                else -> segments.addLast(segment)
            }
        }
        return segments.toList()
    }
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
