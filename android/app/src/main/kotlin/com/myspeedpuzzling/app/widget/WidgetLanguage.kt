package com.myspeedpuzzling.app.widget

import android.content.Context
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.glance.LocalContext
import androidx.glance.appwidget.GlanceAppWidgetManager
import androidx.glance.appwidget.state.updateAppWidgetState
import androidx.glance.currentState
import com.myspeedpuzzling.app.AppLanguage

/** The language the widgets were last told to draw in: a running session composes again only when its state changed */
private val LANGUAGE_KEY = stringPreferencesKey("language")

/** A widget's content in the language chosen in the app's menu (AppLanguage) */
@Composable
fun InAppLanguage(content: @Composable () -> Unit) {
    currentState(LANGUAGE_KEY)
    CompositionLocalProvider(LocalContext provides AppLanguage.context(LocalContext.current), content = content)
}

/** Every placed widget again, after the language changed */
suspend fun redrawWidgets(context: Context, language: String) {
    val manager = GlanceAppWidgetManager(context)
    for (widget in listOf(CommunityWidget(), StatsWidget(), FollowingWidget(), QuickAddWidget())) {
        for (id in manager.getGlanceIds(widget.javaClass)) {
            updateAppWidgetState(context, id) { it[LANGUAGE_KEY] = language }
            widget.update(context, id)
        }
    }
}
