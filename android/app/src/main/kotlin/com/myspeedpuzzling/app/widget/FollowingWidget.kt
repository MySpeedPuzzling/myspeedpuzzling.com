package com.myspeedpuzzling.app.widget

import android.content.Context
import androidx.glance.GlanceId
import androidx.glance.appwidget.GlanceAppWidget
import androidx.glance.appwidget.SizeMode
import androidx.glance.appwidget.provideContent
import androidx.glance.currentState
import androidx.glance.state.PreferencesGlanceStateDefinition

/**
 * "Puzzlers I follow" as a widget of its own in the picker (widget.md "The picker"): the same composition as a
 * community widget placed in that mode before 1.1.0 (PersonalWidgetContent.kt) - those stay as they are.
 */
class FollowingWidget : GlanceAppWidget() {
    override val sizeMode = SizeMode.Responsive(setOf(CommunityWidget.SMALL, CommunityWidget.MEDIUM, CommunityWidget.LARGE))

    override val stateDefinition = PreferencesGlanceStateDefinition

    override suspend fun provideGlance(context: Context, id: GlanceId) {
        val auth = WidgetAuthStore(context)
        val storedPersonal = auth.personalJson()
        val storedSignedIn = auth.token() != null
        provideContent {
            InAppLanguage {
                val json = (currentState(CommunityWidget.PERSONAL_KEY) ?: storedPersonal)?.ifEmpty { null }
                PersonalContent(WidgetMode.FOLLOWING, json?.let(PersonalSnapshot::parse), currentState(CommunityWidget.SIGNED_IN_KEY) ?: storedSignedIn)
            }
        }
    }
}
