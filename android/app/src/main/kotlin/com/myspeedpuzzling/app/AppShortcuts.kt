package com.myspeedpuzzling.app

import android.content.Context
import android.content.Intent
import androidx.core.content.pm.ShortcutInfoCompat
import androidx.core.content.pm.ShortcutManagerCompat
import androidx.core.graphics.drawable.IconCompat
import com.myspeedpuzzling.app.live.LiveCardIntents

/**
 * Home-screen quick actions (long press on the icon - docs/features/mobile-apps/links-and-quick-actions.md): Add time,
 * Stopwatch, Scan, Search. Dynamic shortcuts, set at every start and when the language changes, so the labels follow the app's
 * language (AppLanguage); each opens MainActivity, which routes `/native/shortcut/<name>` into the tab the path configuration names.
 * "Start the stopwatch" also starts it: its page is told the moment of the tap (live/LiveCardTaps.kt, lock-screen.md).
 */
object AppShortcuts {
    const val ACTION = "com.myspeedpuzzling.app.SHORTCUT"
    const val EXTRA_NAME = "shortcut"
    const val STOPWATCH = "stopwatch"

    private class Item(val name: String, val shortLabel: Int, val longLabel: Int, val icon: Int)

    private val items = listOf(
        Item("add", R.string.shortcut_add_short, R.string.shortcut_add_long, R.drawable.ic_shortcut_add),
        Item(STOPWATCH, R.string.shortcut_stopwatch_short, R.string.shortcut_stopwatch_long, R.drawable.ic_shortcut_stopwatch),
        Item("scan", R.string.shortcut_scan_short, R.string.shortcut_scan_long, R.drawable.ic_shortcut_scan),
        Item("search", R.string.shortcut_search_short, R.string.shortcut_search_long, R.drawable.ic_shortcut_search),
    )

    fun publish(context: Context) {
        val shortcuts = items.map { item ->
            ShortcutInfoCompat.Builder(context, item.name)
                .setShortLabel(context.getString(item.shortLabel))
                .setLongLabel(context.getString(item.longLabel))
                .setIcon(IconCompat.createWithResource(context, item.icon))
                .setIntent(
                    if (item.name == STOPWATCH) {
                        LiveCardIntents.start(context)
                    } else {
                        Intent(context, MainActivity::class.java)
                            .setAction(ACTION)
                            .putExtra(EXTRA_NAME, item.name)
                    }
                )
                .build()
        }

        try {
            ShortcutManagerCompat.setDynamicShortcuts(context, shortcuts)
        } catch (e: IllegalStateException) {
            // Rate-limited or a launcher without shortcuts: quick actions are a nicety, never a crash
        }
    }
}
