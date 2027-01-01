package com.myspeedpuzzling.app

import android.app.PendingIntent
import android.content.Intent
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage
import com.myspeedpuzzling.app.live.LiveCardPush
import com.myspeedpuzzling.app.live.LiveCards

/**
 * FCM (docs/features/mobile-apps/push-notifications.md). In the background the system shows our notification messages
 * itself and a tap opens MainActivity with the data as extras; this service only shows them while the app is in front, and
 * draws the lock screen cards (live/) at any time.
 * A new token reaches the server through the page (the `push` component's status on the next page load).
 */
class MspMessagingService : FirebaseMessagingService() {
    override fun onMessageReceived(message: RemoteMessage) {
        // The lock screen card changed elsewhere (lock-screen.md): a data message, so it comes here with the app closed too
        message.data[LiveCardPush.KEY]?.let { data ->
            LiveCardPush.parse(data)?.let { LiveCards.of(this).push(it) }
            return
        }
        val notification = message.notification ?: return
        val category = message.data["category"]?.takeIf { it in PushNotifications.categories } ?: "messages"
        val thread = message.data["thread"] ?: category
        // The conversation is open on screen and shows the message live: no notification over it (R2-10)
        if (PushNotifications.isOnScreen(category, message.data["thread"], message.data["path"], FrontPage.location)) return

        // Through the non-exported alias, like the system's own pushes (MainActivity opens a push path only from there)
        val intent = Intent(PushNotifications.ACTION_OPEN)
            .setClassName(this, PushNotifications.OPEN_ALIAS)
            .addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(PushNotifications.EXTRA_PATH, message.data["path"])
            .putExtra(PushNotifications.EXTRA_TAB, message.data["tab"])
        val pendingIntent = PendingIntent.getActivity(
            this,
            thread.hashCode(),
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val built = NotificationCompat.Builder(this, category)
            .setSmallIcon(R.drawable.ic_notification)
            // Brand coral, as the system's own pushes get it (manifest default_notification_color)
            .setColor(ContextCompat.getColor(this, R.color.msp_primary))
            .setContentTitle(notification.title)
            .setContentText(notification.body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(notification.body))
            .setAutoCancel(true)
            .setContentIntent(pendingIntent)
            .build()

        try {
            // A newer push of the same thread replaces the shown one, like the system does with the tag
            NotificationManagerCompat.from(this).notify(thread, 0, built)
        } catch (e: SecurityException) {
            // Notifications were switched off in the meantime
        }
    }

    override fun onNewToken(token: String) {
        // Nothing to do here: the page registers the current token with the signed-in player's session
    }
}
