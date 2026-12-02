package com.myspeedpuzzling.app.widget

import android.content.Context
import android.util.Log
import androidx.glance.appwidget.GlanceAppWidgetManager
import androidx.glance.appwidget.state.updateAppWidgetState
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf
import com.myspeedpuzzling.app.BuildConfig
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.net.HttpURLConnection
import java.net.URL
import java.util.concurrent.TimeUnit

/**
 * Fetches the community snapshot every 30 minutes while a widget is on the home screen (docs/features/mobile-apps/widget.md)
 * and redraws the widgets. Scheduled from CommunityWidgetReceiver only - never from provideGlance (scheduling work
 * there re-triggers widget updates in a loop).
 */
class CommunityWidgetWorker(context: Context, parameters: WorkerParameters) : CoroutineWorker(context, parameters) {
    override suspend fun doWork(): Result {
        val store = CommunityWidgetStore(applicationContext)
        val now = System.currentTimeMillis()
        if (!inputData.getBoolean(KEY_FORCE, false) && store.notDueYet(now)) return Result.success()

        when (val fetched = fetch(store.etag())) {
            is Fetch.Body -> store.save(fetched.json, fetched.etag, now)
            Fetch.NotModified -> store.touch(now)
            Fetch.Failed -> Unit // keep the last good numbers; the next run tries again
        }
        val json = store.json() ?: return Result.success()
        val widget = CommunityWidget()
        GlanceAppWidgetManager(applicationContext).getGlanceIds(CommunityWidget::class.java).forEach { id ->
            updateAppWidgetState(applicationContext, id) { it[CommunityWidget.SNAPSHOT_KEY] = json }
            widget.update(applicationContext, id)
        }
        return Result.success()
    }

    private sealed interface Fetch {
        data class Body(val json: String, val etag: String?) : Fetch
        data object NotModified : Fetch
        data object Failed : Fetch
    }

    private suspend fun fetch(etag: String?): Fetch = withContext(Dispatchers.IO) {
        val connection = URL("${BuildConfig.BASE_URL}/native/widget/community_v1.json").openConnection() as HttpURLConnection
        try {
            connection.connectTimeout = 15_000
            connection.readTimeout = 15_000
            // The site and its edge recognise the apps by this prefix (src/Services/PlatformDetector.php)
            connection.setRequestProperty("User-Agent", "MySpeedPuzzling Android/${BuildConfig.VERSION_NAME}; widget")
            connection.setRequestProperty("Accept", "application/json")
            etag?.let { connection.setRequestProperty("If-None-Match", it) }
            when (connection.responseCode) {
                HttpURLConnection.HTTP_OK -> {
                    val json = connection.inputStream.bufferedReader().use { it.readText() }
                    if (CommunitySnapshot.parse(json) != null) Fetch.Body(json, connection.getHeaderField("ETag")) else Fetch.Failed
                }
                HttpURLConnection.HTTP_NOT_MODIFIED -> Fetch.NotModified
                else -> {
                    Log.i(TAG, "Community snapshot answered ${connection.responseCode}")
                    Fetch.Failed
                }
            }
        } catch (exception: Exception) {
            Log.i(TAG, "Community snapshot not fetched", exception)
            Fetch.Failed
        } finally {
            connection.disconnect()
        }
    }

    companion object {
        private const val TAG = "CommunityWidget"
        private const val PERIODIC = "community_widget_refresh"
        private const val NOW = "community_widget_refresh_now"
        private const val KEY_FORCE = "force"

        private val online = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

        /** Every 30 minutes while a widget exists; KEEP = calling it again changes nothing */
        fun schedule(context: Context) {
            val request = PeriodicWorkRequestBuilder<CommunityWidgetWorker>(30, TimeUnit.MINUTES).setConstraints(online).build()
            WorkManager.getInstance(context).enqueueUniquePeriodicWork(PERIODIC, ExistingPeriodicWorkPolicy.KEEP, request)
        }

        /** Once, as soon as there is a network - a widget just placed should not wait 30 minutes */
        fun refreshNow(context: Context) {
            val request = OneTimeWorkRequestBuilder<CommunityWidgetWorker>()
                .setConstraints(online)
                .setInputData(workDataOf(KEY_FORCE to true))
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(NOW, ExistingWorkPolicy.KEEP, request)
        }

        fun cancel(context: Context) {
            WorkManager.getInstance(context).cancelUniqueWork(PERIODIC)
            WorkManager.getInstance(context).cancelUniqueWork(NOW)
        }
    }
}
