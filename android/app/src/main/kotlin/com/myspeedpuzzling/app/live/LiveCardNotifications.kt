package com.myspeedpuzzling.app.live

import android.app.AlarmManager
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.myspeedpuzzling.app.AppLanguage
import com.myspeedpuzzling.app.R

/**
 * The card as an ongoing notification (docs/features/mobile-apps/lock-screen.md "As built on Android"): Google's layout, our
 * words, a clock the system runs itself - no foreground service, no wake lock. On Android 16 it asks to be a Live Update
 * (on top of the lock screen, the clock in a chip in the status bar); older phones show the same notification.
 */
class LiveCardNotifications(private val context: Context) : LiveCardScreen {
    private val manager = NotificationManagerCompat.from(context)

    override fun allowed(kind: LiveCardKind?): Boolean = manager.areNotificationsEnabled() &&
        (kind?.let(::listOf) ?: LiveCardKind.entries).any {
            manager.getNotificationChannel(it.channel)?.importance != NotificationManager.IMPORTANCE_NONE
        }

    override fun draw(card: LiveCard, face: LiveCardFace) {
        val builder = NotificationCompat.Builder(context, card.kind.channel)
            .setContentIntent(LiveCardIntents.open(context, card, tap = false))
            .setDeleteIntent(LiveCardIntents.taken(context, card))
        dress(builder, card, face, ContextCompat.getColor(context, R.color.msp_primary), LiveCardIntents.open(context, card, tap = true))

        post(card.kind, builder.build())
        later(card.kind, face.redrawInMs)
    }

    override fun remove(kind: LiveCardKind) {
        manager.cancel(kind.notificationId)
        later(kind, null)
    }

    private fun post(kind: LiveCardKind, notification: Notification) {
        try {
            manager.notify(kind.notificationId, notification)
        } catch (e: SecurityException) {
            // Notifications were switched off in the meantime
        }
    }

    /**
     * The next step of the bar. RTC, not RTC_WAKEUP, and not exact: a sleeping phone is not woken for a bar nobody looks at,
     * the step comes once somebody does
     */
    private fun later(kind: LiveCardKind, inMs: Long?) {
        val alarms = context.getSystemService(AlarmManager::class.java) ?: return
        val redraw = LiveCardIntents.redraw(context, kind)
        if (inMs == null) alarms.cancel(redraw) else alarms.set(AlarmManager.RTC, System.currentTimeMillis() + inMs, redraw)
    }

    companion object {
        /**
         * Without sound and vibration, but not IMPORTANCE_LOW: that is the "Silent" section, which many phones keep off the
         * lock screen. Nor does it pop up (that takes HIGH)
         */
        const val IMPORTANCE = NotificationManager.IMPORTANCE_DEFAULT

        /** Everything of the notification but where it leads (its own function: a unit test has no Intent) */
        internal fun dress(builder: NotificationCompat.Builder, card: LiveCard, face: LiveCardFace, color: Int, button: PendingIntent?) {
            builder.setSmallIcon(R.drawable.ic_notification)
                .setColor(color)
                .setContentTitle(face.title)
                .setContentText(face.text)
                // Both or neither: an ordinary notification can be swiped away on every Android
                .setOngoing(card.goesOn)
                .setRequestPromotedOngoing(card.goesOn)
                .setOnlyAlertOnce(true)
                .setCategory(if (card.kind == LiveCardKind.STOPWATCH) NotificationCompat.CATEGORY_STOPWATCH else NotificationCompat.CATEGORY_EVENT)
                // The words are meant for the lock screen (the website left out what is not)
                .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
                // Of its own: else Android 9-15 folds it away under the app's other notifications once there are four
                .setGroup(card.kind.channel)

            if (face.clock != null) {
                builder.setWhen(face.clock.atMs).setShowWhen(true).setUsesChronometer(true).setChronometerCountDown(face.clock.down)
            } else {
                builder.setShowWhen(false).setSubText(face.still)
                if (card.goesOn) builder.setShortCriticalText(face.still)
            }
            if (face.percent != null) {
                builder.setStyle(
                    NotificationCompat.ProgressStyle()
                        .addProgressSegment(NotificationCompat.ProgressStyle.Segment(100).setColor(color))
                        .setProgress(face.percent)
                )
            } else {
                builder.setStyle(NotificationCompat.BigTextStyle().bigText(face.text))
            }
            card.button?.let { builder.addAction(0, it, button) }
            face.goneInMs?.let { builder.setTimeoutAfter(maxOf(it, 1L)) }
        }

        /** At every app start and when the language changes, like the pushes' - also in a build without Firebase */
        fun createChannels(appContext: Context) {
            val context = AppLanguage.context(appContext)
            val manager = context.getSystemService(NotificationManager::class.java) ?: return
            manager.createNotificationChannels(LiveCardKind.entries.map { kind ->
                val (name, description) = when (kind) {
                    LiveCardKind.STOPWATCH -> R.string.live_channel_stopwatch to R.string.live_channel_stopwatch_description
                    LiveCardKind.ROUND -> R.string.live_channel_round to R.string.live_channel_round_description
                }
                NotificationChannel(kind.channel, context.getString(name), IMPORTANCE).apply {
                    this.description = context.getString(description)
                    setSound(null, null)
                    enableVibration(false)
                    enableLights(false)
                    setShowBadge(false)
                    lockscreenVisibility = Notification.VISIBILITY_PUBLIC
                }
            })
        }
    }
}
