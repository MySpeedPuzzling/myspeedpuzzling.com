package com.myspeedpuzzling.app.widget

import android.content.Context

/** The last good payload (raw JSON), its ETag and when it was fetched - the widget shows it while offline */
class CommunityWidgetStore(context: Context) {
    private val preferences = context.getSharedPreferences("community_widget_v1", Context.MODE_PRIVATE)

    fun json(): String? = preferences.getString(KEY_JSON, null)

    fun snapshot(): CommunitySnapshot? = json()?.let(CommunitySnapshot::parse)

    fun etag(): String? = preferences.getString(KEY_ETAG, null)

    fun save(json: String, etag: String?, nowMillis: Long) {
        preferences.edit().putString(KEY_JSON, json).putString(KEY_ETAG, etag).putLong(KEY_FETCHED_AT, nowMillis).apply()
    }

    fun touch(nowMillis: Long) {
        preferences.edit().putLong(KEY_FETCHED_AT, nowMillis).apply()
    }

    /**
     * The server's refreshAfterSeconds (kept within 30 minutes - 6 hours) has not passed since the last fetch. The
     * periodic work runs every 30 minutes; a longer pause asked by the server skips runs until it is over.
     */
    fun notDueYet(nowMillis: Long): Boolean {
        val fetchedAt = preferences.getLong(KEY_FETCHED_AT, 0L)
        if (fetchedAt == 0L) return false
        val wanted = (snapshot()?.refreshAfterSeconds ?: MINIMUM_SECONDS).coerceIn(MINIMUM_SECONDS, MAXIMUM_SECONDS)
        // A minute of slack: the periodic work does not run to the second
        return nowMillis - fetchedAt < (wanted - 60) * 1000
    }

    /** Whether a widget on the home screen shows personal numbers - the worker keeps it, WidgetComponent reads it */
    fun hasPersonalWidgets(): Boolean = preferences.getBoolean(KEY_HAS_PERSONAL, false)

    fun setHasPersonalWidgets(value: Boolean) {
        if (hasPersonalWidgets() != value) preferences.edit().putBoolean(KEY_HAS_PERSONAL, value).apply()
    }

    private companion object {
        const val KEY_HAS_PERSONAL = "has_personal_widgets"
        const val KEY_JSON = "json"
        const val KEY_ETAG = "etag"
        const val KEY_FETCHED_AT = "fetched_at"
        const val MINIMUM_SECONDS = 30L * 60
        const val MAXIMUM_SECONDS = 6L * 60 * 60
    }
}
