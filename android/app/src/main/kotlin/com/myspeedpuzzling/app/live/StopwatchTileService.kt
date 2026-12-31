package com.myspeedpuzzling.app.live

import android.annotation.SuppressLint
import android.app.PendingIntent
import android.content.ComponentName
import android.content.Context
import android.os.Build
import android.service.quicksettings.Tile
import android.service.quicksettings.TileService
import com.myspeedpuzzling.app.AppLanguage
import com.myspeedpuzzling.app.R

/**
 * "Start stopwatch" in the quick settings (docs/features/mobile-apps/lock-screen.md "As built on Android"): the moment of the
 * tap is noted before the phone asks to be unlocked, then the app opens the stopwatch's page and the page starts it.
 * An "active" tile (AndroidManifest.xml): the app is not started each time somebody pulls the quick settings down.
 */
class StopwatchTileService : TileService() {
    override fun onStartListening() {
        val tile = qsTile ?: return
        tile.label = AppLanguage.context(this).getString(R.string.live_tile_stopwatch)
        tile.state = Tile.STATE_INACTIVE
        tile.updateTile()
    }

    @SuppressLint("StartActivityAndCollapseDeprecated")
    @Suppress("DEPRECATION")
    override fun onClick() {
        val intent = LiveCardIntents.start(this, atMs = System.currentTimeMillis())
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
            // Asks for the PIN by itself. Inside unlockAndRun it would ask a second time while the first is still closing,
            // and the app never opened (seen on Android 16)
            startActivityAndCollapse(
                PendingIntent.getActivity(this, REQUEST, intent, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
            )
        } else if (isLocked) {
            unlockAndRun { startActivityAndCollapse(intent) }
        } else {
            startActivityAndCollapse(intent)
        }
    }

    companion object {
        private const val REQUEST = 7100

        /** The language was changed in the app's menu: the tile takes its new name */
        fun rename(context: Context) = try {
            requestListeningState(context, ComponentName(context, StopwatchTileService::class.java))
        } catch (e: RuntimeException) {
            // A phone without quick settings for apps: nothing to rename
        }
    }
}
