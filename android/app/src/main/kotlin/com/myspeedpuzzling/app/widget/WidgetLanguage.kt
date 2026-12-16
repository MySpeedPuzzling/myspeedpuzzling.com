package com.myspeedpuzzling.app.widget

import android.content.Context
import android.util.Log
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.key
import androidx.datastore.preferences.core.stringPreferencesKey
import androidx.glance.LocalContext
import androidx.glance.appwidget.GlanceAppWidgetManager
import androidx.glance.appwidget.state.updateAppWidgetState
import androidx.glance.currentState
import com.myspeedpuzzling.app.AppLanguage
import java.io.IOException

/** The language the widgets were last told to draw in: a running session composes again only when its state changed */
private val LANGUAGE_KEY = stringPreferencesKey("language")

/**
 * A widget's content in the language chosen in the app's menu (AppLanguage). Keyed by it: from Android 13 on the context
 * stays the same object when the language changes, and a running session would skip every text under it.
 */
@Composable
fun InAppLanguage(content: @Composable () -> Unit) {
    key(currentState(LANGUAGE_KEY)) {
        CompositionLocalProvider(LocalContext provides AppLanguage.context(LocalContext.current), content = content)
    }
}

/** Every placed widget again, after the language changed */
suspend fun redrawWidgets(context: Context, language: String) {
    val manager = GlanceAppWidgetManager(context)
    for (widget in listOf(CommunityWidget(), StatsWidget(), FollowingWidget(), QuickAddWidget())) {
        for (id in manager.getGlanceIds(widget.javaClass)) {
            try {
                updateAppWidgetState(context, id) { it[LANGUAGE_KEY] = language }
                widget.update(context, id)
            } catch (e: IOException) {
                // A full disk: this widget keeps the old language until its next refresh
                Log.w("WidgetLanguage", "Widget not redrawn", e)
            }
        }
    }
}
