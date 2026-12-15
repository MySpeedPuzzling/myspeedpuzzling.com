package com.myspeedpuzzling.app.widget

import android.content.Context
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.glance.LocalContext
import androidx.glance.appwidget.updateAll
import com.myspeedpuzzling.app.AppLanguage

/** A widget's content in the language chosen in the app's menu (AppLanguage), read again at every drawing */
@Composable
fun InAppLanguage(content: @Composable () -> Unit) {
    CompositionLocalProvider(LocalContext provides AppLanguage.context(LocalContext.current), content = content)
}

/** Every placed widget again, after the language changed */
suspend fun redrawWidgets(context: Context) {
    listOf(CommunityWidget(), StatsWidget(), FollowingWidget(), QuickAddWidget()).forEach { it.updateAll(context) }
}
