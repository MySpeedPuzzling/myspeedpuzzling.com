package com.myspeedpuzzling.app.widget

import android.content.Context
import androidx.glance.appwidget.GlanceAppWidgetManager
import androidx.glance.appwidget.state.updateAppWidgetState
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import java.time.Duration
import java.time.LocalDate
import java.time.ZonedDateTime
import java.util.concurrent.TimeUnit

/**
 * Draws "My puzzling" again once the phone's new day began: a streak whose last day is now before yesterday ends and the
 * calendar's "today" moves, also on a phone without a network - the 30-minute refresh (CommunityWidgetWorker) runs only
 * online. Works with what is stored, asks the server nothing, and runs only while such a widget is placed.
 */
class WidgetMidnightWorker(context: Context, parameters: WorkerParameters) : CoroutineWorker(context, parameters) {
    override suspend fun doWork(): Result {
        val ids = GlanceAppWidgetManager(applicationContext).getGlanceIds(StatsWidget::class.java)
        if (ids.isEmpty()) return Result.success()
        ids.forEach { id ->
            updateAppWidgetState(applicationContext, id) { it[StatsWidget.DAY_KEY] = LocalDate.now().toString() }
            StatsWidget().update(applicationContext, id)
        }
        // APPEND: this very work still holds the unique name; the next one waits for it
        enqueue(applicationContext, ExistingWorkPolicy.APPEND_OR_REPLACE)
        return Result.success()
    }

    companion object {
        private const val NAME = "msp_widget_midnight"

        /** KEEP: one waiting is enough - called on every refresh while a "My puzzling" widget exists */
        fun schedule(context: Context) = enqueue(context, ExistingWorkPolicy.KEEP)

        fun cancel(context: Context) {
            WorkManager.getInstance(context).cancelUniqueWork(NAME)
        }

        private fun enqueue(context: Context, policy: ExistingWorkPolicy) {
            val request = OneTimeWorkRequestBuilder<WidgetMidnightWorker>()
                .setInitialDelay(secondsToNextDay(ZonedDateTime.now()), TimeUnit.SECONDS)
                .build()
            WorkManager.getInstance(context).enqueueUniqueWork(NAME, policy, request)
        }

        /** A minute into the next day, by the calendar: a day with a clock change has 23 or 25 hours */
        internal fun secondsToNextDay(now: ZonedDateTime): Long =
            Duration.between(now, now.toLocalDate().plusDays(1).atStartOfDay(now.zone).plusMinutes(1)).seconds
    }
}
