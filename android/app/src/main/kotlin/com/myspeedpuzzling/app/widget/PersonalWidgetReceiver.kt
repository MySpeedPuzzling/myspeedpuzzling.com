package com.myspeedpuzzling.app.widget

import android.appwidget.AppWidgetManager
import android.content.Context
import androidx.glance.appwidget.GlanceAppWidgetReceiver

/**
 * A widget that shows the signed-in player's payload (`me_v1.json`): its receiver keeps the shared refresh running
 * (CommunityWidgetWorker) and says that a personal widget exists, so a page's token is followed by a fetch.
 */
abstract class PersonalWidgetReceiver : GlanceAppWidgetReceiver() {
    override fun onEnabled(context: Context) {
        super.onEnabled(context)
        CommunityWidgetStore(context).setHasPersonalWidgets(true)
        CommunityWidgetWorker.schedule(context)
        CommunityWidgetWorker.refreshNow(context)
    }

    override fun onUpdate(context: Context, appWidgetManager: AppWidgetManager, appWidgetIds: IntArray) {
        super.onUpdate(context, appWidgetManager, appWidgetIds)
        CommunityWidgetStore(context).setHasPersonalWidgets(true)
        // After an app update or a reboot the schedule may be gone; KEEP makes this a no-op otherwise
        CommunityWidgetWorker.schedule(context)
        // Nothing fetched yet, or stored by a version whose payload had no statistics
        if (WidgetAuthStore(context).personal()?.stats == null) CommunityWidgetWorker.refreshNow(context)
    }

    override fun onDisabled(context: Context) {
        super.onDisabled(context)
        CommunityWidgetWorker.cancelWithoutWidgets(context)
    }
}
