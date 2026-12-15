package com.myspeedpuzzling.app.widget

import androidx.glance.appwidget.GlanceAppWidget

/** "My puzzling" in the widget picker (StatsWidget) */
class StatsWidgetReceiver : PersonalWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = StatsWidget()
}
