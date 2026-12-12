package com.myspeedpuzzling.app.widget

import android.content.Context
import android.content.SharedPreferences

/**
 * The personal widget's token (docs/features/mobile-apps/widget.md "Personal widget"): handed over by the signed-in
 * page through the bridge component `widget` (WidgetComponent), sent only to `/native/widget/me_v1.json`, never logged.
 * App-private storage; forgotten on sign-out, on another account and when the server refuses it (401). The personal
 * payload is kept next to it and goes with it.
 */
class WidgetAuthStore internal constructor(private val preferences: SharedPreferences) {
    constructor(context: Context) : this(context.getSharedPreferences("widget_auth_v1", Context.MODE_PRIVATE))

    fun token(): String? = preferences.getString(KEY_TOKEN, null)

    fun account(): String? = preferences.getString(KEY_ACCOUNT, null)

    fun personalJson(): String? = preferences.getString(KEY_PERSONAL, null)

    fun personal(): PersonalSnapshot? = personalJson()?.let(PersonalSnapshot::parse)

    fun personalFetchedAt(): Long = preferences.getLong(KEY_PERSONAL_AT, 0L)

    /** What the page said; returns what changed, so the caller refreshes the widgets only then */
    fun accept(token: String?, account: String?): WidgetTokenChange = synchronized(LOCK) {
        val change = WidgetTokenChange.of(token(), account(), token, account)
        when (change) {
            WidgetTokenChange.NONE -> Unit
            WidgetTokenChange.REFRESHED -> preferences.edit().putString(KEY_TOKEN, token).apply()
            WidgetTokenChange.NEW_ACCOUNT -> preferences.edit().clear().putString(KEY_TOKEN, token).putString(KEY_ACCOUNT, account).apply()
            WidgetTokenChange.SIGNED_OUT -> preferences.edit().clear().apply()
        }
        change
    }

    /**
     * Stores the payload fetched with [fetchedWith] - only while that is still the stored token. A fetch takes seconds;
     * meanwhile a page may have signed out or switched the account, and account A's numbers must never land after the
     * switch to B. Returns whether it was stored.
     */
    fun savePersonalIfToken(fetchedWith: String, json: String, nowMillis: Long): Boolean = synchronized(LOCK) {
        if (token() != fetchedWith) return false
        preferences.edit().putString(KEY_PERSONAL, json).putLong(KEY_PERSONAL_AT, nowMillis).apply()
        true
    }

    /**
     * The server refused [refused] (401: a new password, a sign-out elsewhere, expired): forget it and its numbers - only
     * while it is still the stored token, so a 401 on an old token never wipes the fresh one a page just handed over.
     * The next app page brings a new one. Returns whether it forgot.
     */
    fun forgetIfToken(refused: String): Boolean = synchronized(LOCK) {
        if (token() != refused) return false
        preferences.edit().clear().apply()
        true
    }

    private companion object {
        /** One store for the process: the bridge (main thread) and the worker (IO) compare and write under it */
        val LOCK = Any()
        const val KEY_TOKEN = "token"
        const val KEY_ACCOUNT = "account"
        const val KEY_PERSONAL = "personal_json"
        const val KEY_PERSONAL_AT = "personal_fetched_at"
    }
}

/** How a page's report changes the stored token - pure, so the rules are tested without Android */
enum class WidgetTokenChange {
    /** The same token as stored (the token is the same all day) */
    NONE,

    /** A new token of the same account (next day, after a sign-out elsewhere) - the numbers stay */
    REFRESHED,

    /** Signed in, or another account: the previous account's numbers must go at once */
    NEW_ACCOUNT,

    /** Signed out: token and numbers go */
    SIGNED_OUT;

    companion object {
        fun of(storedToken: String?, storedAccount: String?, token: String?, account: String?): WidgetTokenChange = when {
            token.isNullOrEmpty() || account.isNullOrEmpty() -> if (storedToken == null && storedAccount == null) NONE else SIGNED_OUT
            account != storedAccount -> NEW_ACCOUNT
            token != storedToken -> REFRESHED
            else -> NONE
        }
    }
}
