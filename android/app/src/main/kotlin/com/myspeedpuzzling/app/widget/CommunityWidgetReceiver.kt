package com.myspeedpuzzling.app.widget

import android.appwidget.AppWidgetManager
import android.content.Context
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.GlanceAppWidgetReceiver

/** The home-screen widget's entry in the manifest; owns the refresh schedule (CommunityWidgetWorker) */
class CommunityWidgetReceiver : GlanceAppWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = CommunityWidget()

    override fun onEnabled(context: Context) {
        super.onEnabled(context)
        CommunityWidgetWorker.schedule(context)
        CommunityWidgetWorker.refreshNow(context)
    }

    override fun onUpdate(context: Context, appWidgetManager: AppWidgetManager, appWidgetIds: IntArray) {
        super.onUpdate(context, appWidgetManager, appWidgetIds)
        // After an app update or a reboot the schedule may be gone; KEEP makes this a no-op otherwise
        CommunityWidgetWorker.schedule(context)
        if (CommunityWidgetStore(context).snapshot() == null) CommunityWidgetWorker.refreshNow(context)
    }

    override fun onDisabled(context: Context) {
        super.onDisabled(context)
        CommunityWidgetWorker.cancelWithoutWidgets(context)
    }
}
