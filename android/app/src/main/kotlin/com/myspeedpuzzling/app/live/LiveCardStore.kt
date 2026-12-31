package com.myspeedpuzzling.app.live

import android.content.Context
import android.content.SharedPreferences
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject

/**
 * The cards on this phone, on disk: a push, a swipe and a restart of the phone all find the app closed. App-private, never
 * backed up (allowBackup is off) and never logged.
 */
class LiveCardStore internal constructor(private val preferences: SharedPreferences) {
    constructor(context: Context) : this(context.getSharedPreferences("msp_live_cards", Context.MODE_PRIVATE))

    /** A card that is not shown any more: [swiped] away by the person, or ended */
    data class Past(val id: String, val rev: Long, val swiped: Boolean)

    fun card(kind: LiveCardKind): LiveCard? = LiveCard.parse(preferences.getString(cardKey(kind), null))

    /** When the system takes the drawn notification away by itself, null = never */
    fun until(kind: LiveCardKind): Long? = preferences.getLong(untilKey(kind), 0L).takeIf { it > 0L }

    fun keep(card: LiveCard, until: Long?) {
        preferences.edit()
            .putString(cardKey(card.kind), card.json)
            .putLong(untilKey(card.kind), until ?: 0L)
            .putString(pastKey(card.kind), write(pasts(card.kind).filterNot { it.id == card.id }))
            .apply()
    }

    fun drop(kind: LiveCardKind) {
        preferences.edit().remove(cardKey(kind)).remove(untilKey(kind)).apply()
    }

    fun past(kind: LiveCardKind, id: String): Past? = pasts(kind).firstOrNull { it.id == id }

    fun remember(kind: LiveCardKind, past: Past) {
        val kept = (pasts(kind).filterNot { it.id == past.id } + past).takeLast(KEPT)
        preferences.edit().putString(pastKey(kind), write(kept)).apply()
    }

    fun account(): String? = preferences.getString(ACCOUNT, null)

    fun signedOut(): Boolean = preferences.getBoolean(SIGNED_OUT, false)

    /** Nothing of the account before stays */
    fun startOver(account: String?, signedOut: Boolean) {
        preferences.edit().clear().putString(ACCOUNT, account).putBoolean(SIGNED_OUT, signedOut).apply()
    }

    fun signedInAs(account: String?) {
        val edit = preferences.edit().putBoolean(SIGNED_OUT, false)
        if (account != null) edit.putString(ACCOUNT, account)
        edit.apply()
    }

    private fun pasts(kind: LiveCardKind): List<Past> = try {
        val list = JSONArray(preferences.getString(pastKey(kind), null) ?: "[]")
        (0 until list.length()).map { list.getJSONObject(it) }.map { Past(it.getString("id"), it.getLong("rev"), it.getBoolean("swiped")) }
    } catch (e: JSONException) {
        emptyList()
    }

    private fun write(pasts: List<Past>): String =
        JSONArray(pasts.map { JSONObject().put("id", it.id).put("rev", it.rev).put("swiped", it.swiped) }).toString()

    private fun cardKey(kind: LiveCardKind) = "${kind.wire}.card"
    private fun untilKey(kind: LiveCardKind) = "${kind.wire}.until"
    private fun pastKey(kind: LiveCardKind) = "${kind.wire}.past"

    private companion object {
        const val ACCOUNT = "account"
        const val SIGNED_OUT = "signed_out"
        const val KEPT = 20
    }
}
