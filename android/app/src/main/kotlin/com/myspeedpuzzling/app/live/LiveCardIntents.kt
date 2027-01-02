package com.myspeedpuzzling.app.live

import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import com.myspeedpuzzling.app.PushNotifications

/**
 * What a tap on the card, its button, the tile and the icon's quick action open: always through the non-exported alias
 * of the pushes (AndroidManifest.xml), so no other app can start or continue a stopwatch (MainActivity.openLiveCard).
 */
object LiveCardIntents {
    const val ACTION = "com.myspeedpuzzling.app.OPEN_LIVE_CARD"
    const val EXTRA_TAP = "live_tap"
    const val EXTRA_CARD = "live_card_id"
    const val EXTRA_KIND = "live_card_kind"
    const val EXTRA_AT = "live_tap_at"

    /** [atMs] = the moment of the tap when it is known; else MainActivity notes it as it opens */
    fun start(context: Context, atMs: Long? = null): Intent = Intent(ACTION)
        .setClassName(context, PushNotifications.OPEN_ALIAS)
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
        .putExtra(EXTRA_TAP, "start")
        .apply { atMs?.let { putExtra(EXTRA_AT, it) } }

    /** The card's page; with [tap] the button's "Continue" */
    fun open(context: Context, card: LiveCard, tap: Boolean): PendingIntent {
        val intent = Intent(ACTION)
            .setClassName(context, PushNotifications.OPEN_ALIAS)
            .addFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(PushNotifications.EXTRA_PATH, card.path)
            .putExtra(EXTRA_KIND, card.kind.wire)
            .putExtra(EXTRA_CARD, card.id)
        if (tap && card.action == LiveCardAction.CONTINUE) intent.putExtra(EXTRA_TAP, LiveCardAction.CONTINUE.wire)

        return PendingIntent.getActivity(context, card.kind.notificationId * 2 + (if (tap) 1 else 0), intent, FLAGS)
    }

    fun taken(context: Context, card: LiveCard): PendingIntent = PendingIntent.getBroadcast(
        context, card.kind.notificationId,
        Intent(context, LiveCardReceiver::class.java).setAction(LiveCardReceiver.TAKEN).putExtra(EXTRA_CARD, card.id),
        FLAGS
    )

    fun redraw(context: Context, kind: LiveCardKind): PendingIntent = PendingIntent.getBroadcast(
        context, kind.notificationId,
        Intent(context, LiveCardReceiver::class.java).setAction(LiveCardReceiver.REDRAW).putExtra(EXTRA_KIND, kind.wire),
        FLAGS
    )

    private const val FLAGS = PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
}
