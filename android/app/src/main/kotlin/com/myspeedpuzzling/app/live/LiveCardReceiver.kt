package com.myspeedpuzzling.app.live

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/**
 * What the system tells about the cards while the app may be closed (not exported: the system and the app itself only):
 * the notification is gone, the bar should move on, the phone or the app was restarted and forgot its notifications.
 */
class LiveCardReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val cards = LiveCards.of(context)
        when (intent.action) {
            TAKEN -> intent.getStringExtra(LiveCardIntents.EXTRA_CARD)?.let(cards::taken)
            REDRAW -> LiveCardKind.of(intent.getStringExtra(LiveCardIntents.EXTRA_KIND))?.let(cards::redraw)
            Intent.ACTION_BOOT_COMPLETED, Intent.ACTION_MY_PACKAGE_REPLACED -> cards.restore()
        }
    }

    companion object {
        const val TAKEN = "com.myspeedpuzzling.app.LIVE_CARD_TAKEN"
        const val REDRAW = "com.myspeedpuzzling.app.LIVE_CARD_REDRAW"
    }
}
