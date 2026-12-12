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
 * "What should the widget show?" (docs/features/mobile-apps/widget.md "Personal widget"): asked when a widget is placed
 * and from its "Reconfigure" (Android 12+). The choice lives in that widget's Glance state (CommunityWidget.MODE_KEY),
 * so two widgets can show two things. Back = cancelled: a widget being placed is not added, a reconfigured one keeps
 * what it showed. The personal choices work only signed in - said under the list, never refused (the widget asks to
 * open the app signed in until a token arrives). Android 9-11 have no Reconfigure: remove and place the widget again.
 */
class CommunityWidgetConfigActivity : AppCompatActivity() {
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
        val modes = findViewById<RadioGroup>(R.id.widget_config_modes)
        val signInNote = findViewById<View>(R.id.widget_config_sign_in)
        val signedIn = WidgetAuthStore(this).token() != null

        modes.setOnCheckedChangeListener { _, checkedId ->
            signInNote.visibility = if (!signedIn && modeOf(checkedId).personal) View.VISIBLE else View.GONE
        }

        lifecycleScope.launch {
            val current = glanceId()?.let { id ->
                WidgetMode.fromKey(getAppWidgetState(this@CommunityWidgetConfigActivity, PreferencesGlanceStateDefinition, id)[CommunityWidget.MODE_KEY])
            } ?: WidgetMode.COMMUNITY
            if (savedInstanceState == null) modes.check(idOf(current))
        }

        findViewById<View>(R.id.widget_config_done).setOnClickListener {
            save(modeOf(modes.checkedRadioButtonId))
        }
    }

    private fun save(mode: WidgetMode) {
        lifecycleScope.launch {
            val context = applicationContext
            val id = glanceId()
            if (id != null) {
                updateAppWidgetState(context, id) { it[CommunityWidget.MODE_KEY] = mode.key }
                CommunityWidget().update(context, id)
            }
            CommunityWidgetWorker.schedule(context)
            // Fetches what the new choice needs at once - the worker counts the personal widgets again first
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

    private fun modeOf(checkedId: Int): WidgetMode = when (checkedId) {
        R.id.widget_mode_me -> WidgetMode.ME
        R.id.widget_mode_following -> WidgetMode.FOLLOWING
        else -> WidgetMode.COMMUNITY
    }

    private fun idOf(mode: WidgetMode): Int = when (mode) {
        WidgetMode.COMMUNITY -> R.id.widget_mode_community
        WidgetMode.ME -> R.id.widget_mode_me
        WidgetMode.FOLLOWING -> R.id.widget_mode_following
    }
}
