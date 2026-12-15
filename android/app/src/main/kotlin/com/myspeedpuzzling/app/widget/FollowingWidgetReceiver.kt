package com.myspeedpuzzling.app.widget

import androidx.glance.appwidget.GlanceAppWidget

/** "Puzzlers I follow" in the widget picker (FollowingWidget) */
class FollowingWidgetReceiver : PersonalWidgetReceiver() {
    override val glanceAppWidget: GlanceAppWidget = FollowingWidget()
}
