package com.myspeedpuzzling.app.widget

import android.appwidget.AppWidgetManager
import android.content.Intent
import android.os.Bundle
import android.view.View
import android.widget.RadioGroup
import androidx.appcompat.app.AppCompatActivity
import androidx.glance.appwidget.GlanceAppWidgetManager
import androidx.glance.appwidget.state.getAppWidgetState
import androidx.glance.appwidget.state.updateAppWidgetState
import androidx.glance.state.PreferencesGlanceStateDefinition
import androidx.lifecycle.lifecycleScope
import com.myspeedpuzzling.app.R
import kotlinx.coroutines.launch

/**
 * "This month" or "This year" (docs/features/mobile-apps/widget.md "My puzzling"): asked when the widget is placed and
 * from its "Reconfigure" (Android 12+). The choice lives in that widget's Glance state (StatsWidget.PERIOD_KEY), so one
 * widget can show the month and another the year. Back = cancelled: a widget being placed is not added, a reconfigured
 * one keeps its period. Signed out it says so under the choice and never refuses. Android 9-11 have no Reconfigure:
 * remove the widget and place it again.
 */
class StatsWidgetConfigActivity : AppCompatActivity() {
    private var appWidgetId = AppWidgetManager.INVALID_APPWIDGET_ID

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        appWidgetId = intent?.extras?.getInt(AppWidgetManager.EXTRA_APPWIDGET_ID, AppWidgetManager.INVALID_APPWIDGET_ID)
            ?: AppWidgetManager.INVALID_APPWIDGET_ID
        setResult(RESULT_CANCELED, resultIntent())
        if (appWidgetId == AppWidgetManager.INVALID_APPWIDGET_ID) {
            finish()
            return
        }

        setContentView(R.layout.msp_widget_config)
        val periods = findViewById<RadioGroup>(R.id.widget_config_periods)
        findViewById<View>(R.id.widget_config_sign_in).visibility = if (WidgetAuthStore(this).token() == null) View.VISIBLE else View.GONE

        lifecycleScope.launch {
            val current = glanceId()?.let { id ->
                StatsPeriod.fromKey(getAppWidgetState(this@StatsWidgetConfigActivity, PreferencesGlanceStateDefinition, id)[StatsWidget.PERIOD_KEY])
            } ?: StatsPeriod.MONTH
            if (savedInstanceState == null) periods.check(if (current == StatsPeriod.YEAR) R.id.widget_period_year else R.id.widget_period_month)
        }

        findViewById<View>(R.id.widget_config_done).setOnClickListener {
            save(if (periods.checkedRadioButtonId == R.id.widget_period_year) StatsPeriod.YEAR else StatsPeriod.MONTH)
        }
    }

    private fun save(period: StatsPeriod) {
        lifecycleScope.launch {
            val context = applicationContext
            glanceId()?.let { id ->
                updateAppWidgetState(context, id) { it[StatsWidget.PERIOD_KEY] = period.key }
                StatsWidget().update(context, id)
            }
            CommunityWidgetStore(context).setHasPersonalWidgets(true)
            CommunityWidgetWorker.schedule(context)
            CommunityWidgetWorker.refreshNow(context)
            setResult(RESULT_OK, resultIntent())
            finish()
        }
    }

    private suspend fun glanceId() = try {
        GlanceAppWidgetManager(applicationContext).getGlanceIdBy(appWidgetId)
    } catch (_: IllegalArgumentException) {
        null
    }

    private fun resultIntent() = Intent().putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, appWidgetId)
}
