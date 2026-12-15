package com.myspeedpuzzling.app.widget

import android.appwidget.AppWidgetManager
import android.content.ComponentName
import android.content.Context
import android.util.Log
import androidx.glance.GlanceId
import androidx.glance.appwidget.GlanceAppWidgetManager
import androidx.glance.appwidget.state.getAppWidgetState
import androidx.glance.appwidget.state.updateAppWidgetState
import androidx.glance.state.PreferencesGlanceStateDefinition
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
import java.time.LocalDate
import java.util.concurrent.TimeUnit

/**
 * Fetches the widgets' payloads every 30 minutes while a widget is on the home screen (docs/features/mobile-apps/widget.md)
 * and redraws the widgets - Community today, My puzzling (StatsWidget) and Puzzlers I follow (FollowingWidget): the
 * community snapshot while a widget shows it, and - only while a widget shows the player's own numbers or the puzzlers
 * they follow and the app handed over a token - the personal one (`me_v1.json`). Scheduled from the widgets' receivers,
 * the configuration screen and WidgetComponent only - never from provideGlance (scheduling
 * work there re-triggers widget updates in a loop).
 */
class CommunityWidgetWorker(context: Context, parameters: WorkerParameters) : CoroutineWorker(context, parameters) {
    override suspend fun doWork(): Result {
        val context = applicationContext
        val store = CommunityWidgetStore(context)
        val auth = WidgetAuthStore(context)
        val now = System.currentTimeMillis()
        val force = inputData.getBoolean(KEY_FORCE, false)
        val personalOnly = inputData.getBoolean(KEY_PERSONAL_ONLY, false)

        val manager = GlanceAppWidgetManager(context)
        val communityIds = manager.getGlanceIds(CommunityWidget::class.java)
        val statsIds = manager.getGlanceIds(StatsWidget::class.java)
        val followingIds = manager.getGlanceIds(FollowingWidget::class.java)
        // A community widget placed before 1.1.0 may show My stats or Puzzlers I follow (WidgetMode) - and keeps doing so
        val modes = communityIds.map { id ->
            WidgetMode.fromKey(getAppWidgetState(context, PreferencesGlanceStateDefinition, id)[CommunityWidget.MODE_KEY])
        }
        val anyPersonal = statsIds.isNotEmpty() || followingIds.isNotEmpty() || modes.any { it.personal }
        store.setHasPersonalWidgets(anyPersonal)
        if (statsIds.isNotEmpty()) WidgetMidnightWorker.schedule(context)

        if (!personalOnly && modes.any { !it.personal } && (force || !store.notDueYet(now))) {
            when (val fetched = fetch("/native/widget/community_v1.json", etag = store.etag(), token = null)) {
                is Fetch.Body -> if (CommunitySnapshot.parse(fetched.json) != null) store.save(fetched.json, fetched.etag, now)
                Fetch.NotModified -> store.touch(now)
                Fetch.Unauthorized, Fetch.Failed -> Unit // keep the last good numbers; the next run tries again
            }
        }

        val token = auth.token()
        if (anyPersonal && token != null && (force || personalOnly || lacksStats(statsIds, auth) || WidgetSchedule.personalDue(auth.personalFetchedAt(), auth.personal()?.refreshAfterSeconds, now))) {
            when (val fetched = fetch("/native/widget/me_v1.json", etag = null, token = token)) {
                // Compare-and-set: a page may have switched the account or signed out during the fetch
                is Fetch.Body -> if (PersonalSnapshot.parse(fetched.json) != null) auth.savePersonalIfToken(token, fetched.json, now)
                // A new password, a sign-out elsewhere, expired: the next app page brings a new token
                Fetch.Unauthorized -> auth.forgetIfToken(token)
                Fetch.NotModified, Fetch.Failed -> Unit
            }
        }

        val community = store.json()
        val personal = auth.personalJson()
        val signedIn = auth.token() != null
        listOf(CommunityWidget() to communityIds, StatsWidget() to statsIds, FollowingWidget() to followingIds).forEach { (widget, ids) ->
            ids.forEach { id ->
                updateAppWidgetState(context, id) { state ->
                    if (widget is CommunityWidget) community?.let { state[CommunityWidget.SNAPSHOT_KEY] = it }
                    if (widget is StatsWidget) state[StatsWidget.DAY_KEY] = LocalDate.now().toString()
                    state[CommunityWidget.PERSONAL_KEY] = personal ?: ""
                    state[CommunityWidget.SIGNED_IN_KEY] = signedIn
                }
                widget.update(context, id)
            }
        }
        return Result.success()
    }

    /** The stored payload is from before the server sent statistics: "My puzzling" must not wait until it is due */
    private fun lacksStats(statsIds: List<GlanceId>, auth: WidgetAuthStore): Boolean = statsIds.isNotEmpty() && auth.personal()?.stats == null

    private sealed interface Fetch {
        data class Body(val json: String, val etag: String?) : Fetch
        data object NotModified : Fetch
        data object Unauthorized : Fetch
        data object Failed : Fetch
    }

    private suspend fun fetch(path: String, etag: String?, token: String?): Fetch = withContext(Dispatchers.IO) {
        val connection = URL("${BuildConfig.BASE_URL}$path").openConnection() as HttpURLConnection
        try {
            connection.connectTimeout = 15_000
            connection.readTimeout = 15_000
            connection.useCaches = token == null
            // The site and its edge recognise the apps by this prefix (src/Services/PlatformDetector.php)
            connection.setRequestProperty("User-Agent", "MySpeedPuzzling Android/${BuildConfig.VERSION_NAME}; widget")
            connection.setRequestProperty("Accept", "application/json")
            etag?.let { connection.setRequestProperty("If-None-Match", it) }
            token?.let { connection.setRequestProperty("Authorization", "Bearer $it") }
            when (connection.responseCode) {
                HttpURLConnection.HTTP_OK -> Fetch.Body(connection.inputStream.bufferedReader().use { it.readText() }, connection.getHeaderField("ETag"))
                HttpURLConnection.HTTP_NOT_MODIFIED -> Fetch.NotModified
                HttpURLConnection.HTTP_UNAUTHORIZED -> Fetch.Unauthorized
                else -> {
                    // The path only - never the token
                    Log.i(TAG, "Widget payload $path answered ${connection.responseCode}")
                    Fetch.Failed
                }
            }
        } catch (exception: Exception) {
            Log.i(TAG, "Widget payload $path not fetched: ${exception.javaClass.simpleName}")
            Fetch.Failed
        } finally {
            connection.disconnect()
        }
    }

    companion object {
        private const val TAG = "CommunityWidget"
        private const val PERIODIC = "community_widget_refresh"
        private const val NOW = "community_widget_refresh_now"
        private const val PERSONAL_NOW = "community_widget_refresh_personal"
        private const val KEY_FORCE = "force"
        private const val KEY_PERSONAL_ONLY = "personal_only"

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

        /**
         * The personal payload now (a token arrived, another account, a widget switched to a personal mode) - only
         * while a widget shows personal numbers. [redrawFirst]: signed out or another account - the widgets drop the
         * previous account's numbers even without a network.
         */
        fun refreshPersonal(context: Context, redrawFirst: Boolean = false) {
            if (!CommunityWidgetStore(context).hasPersonalWidgets()) return
            val builder = OneTimeWorkRequestBuilder<CommunityWidgetWorker>()
                .setInputData(workDataOf(KEY_PERSONAL_ONLY to true))
            if (!redrawFirst) builder.setConstraints(online)
            WorkManager.getInstance(context).enqueueUniqueWork(PERSONAL_NOW, ExistingWorkPolicy.REPLACE, builder.build())
        }

        /**
         * The last widget of one kind was removed: the refresh ends only when no widget of any kind that needs it is
         * left (the quick-add widget fetches nothing and does not count)
         */
        fun cancelWithoutWidgets(context: Context) {
            val manager = AppWidgetManager.getInstance(context)
            fun placed(receiver: Class<*>) = manager.getAppWidgetIds(ComponentName(context, receiver)).isNotEmpty()

            if (!placed(StatsWidgetReceiver::class.java)) WidgetMidnightWorker.cancel(context)
            if (listOf(CommunityWidgetReceiver::class.java, StatsWidgetReceiver::class.java, FollowingWidgetReceiver::class.java).any(::placed)) return

            CommunityWidgetStore(context).setHasPersonalWidgets(false)
            WorkManager.getInstance(context).cancelUniqueWork(PERIODIC)
            WorkManager.getInstance(context).cancelUniqueWork(NOW)
            WorkManager.getInstance(context).cancelUniqueWork(PERSONAL_NOW)
        }
    }
}

/** When the personal payload is asked for again - pure, tested in WidgetScheduleTest */
object WidgetSchedule {
    private const val MINIMUM_SECONDS = 30L * 60
    private const val MAXIMUM_SECONDS = 6L * 60 * 60

    fun personalDue(fetchedAtMillis: Long, refreshAfterSeconds: Long?, nowMillis: Long): Boolean {
        if (fetchedAtMillis == 0L) return true
        val wanted = (refreshAfterSeconds ?: MINIMUM_SECONDS).coerceIn(MINIMUM_SECONDS, MAXIMUM_SECONDS)
        // A minute of slack: the periodic work does not run to the second
        return nowMillis - fetchedAtMillis >= (wanted - 60) * 1000
    }
}
