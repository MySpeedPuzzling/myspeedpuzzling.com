package com.myspeedpuzzling.app.widget

import org.json.JSONObject
import java.time.Instant
import java.time.OffsetDateTime

/**
 * The payload of `/native/widget/community_v1.json` (src/Services/Native/NativeWidgetCommunity.php,
 * docs/features/mobile-apps/widget.md). Version 1 only ever gains fields: everything the widget can live without is
 * optional here.
 */
data class CommunitySnapshot(
    val version: Int,
    val generatedAt: Instant?,
    val refreshAfterSeconds: Long?,
    val solved: Int,
    val puzzlers: Int,
    val pieces: Long,
    val fastest: Solve?,
    val latest: List<Solve>,
    val mostSolved: MostSolved?,
    val allTimeSolved: Long?,
) {
    /** The puzzle solved most often - the highlight when no fastest solve is plausible (nobody named) */
    data class MostSolved(val puzzle: String, val brand: String?, val pieces: Int, val solves: Int)

    /** A named solo solve: a public player nobody blocked (the server decides) */
    data class Solve(
        val seconds: Int?,
        val pieces: Int,
        val puzzle: String,
        val brand: String?,
        val player: String,
        val country: String?,
        val at: Instant?,
    )

    companion object {
        /** Null for anything that is not a version 1 payload - the widget then keeps what it had */
        fun parse(json: String): CommunitySnapshot? = try {
            val root = JSONObject(json)
            val version = root.getInt("version")
            if (version != 1) {
                null
            } else {
                val last24h = root.getJSONObject("last24h")
                val latest = root.optJSONArray("latest")
                CommunitySnapshot(
                    version = version,
                    generatedAt = instant(root.optString("generatedAt", "")),
                    refreshAfterSeconds = if (root.has("refreshAfterSeconds") && !root.isNull("refreshAfterSeconds")) root.getLong("refreshAfterSeconds") else null,
                    solved = last24h.getInt("solved"),
                    puzzlers = last24h.getInt("puzzlers"),
                    pieces = last24h.getLong("pieces"),
                    fastest = root.optJSONObject("fastest")?.let(::solve),
                    latest = if (latest == null) emptyList() else (0 until latest.length()).mapNotNull { latest.optJSONObject(it)?.let(::solve) },
                    mostSolved = root.optJSONObject("mostSolved")?.let {
                        MostSolved(
                            puzzle = it.getString("puzzle"),
                            brand = if (it.isNull("brand")) null else it.optString("brand"),
                            pieces = it.getInt("pieces"),
                            solves = it.getInt("solves"),
                        )
                    },
                    allTimeSolved = root.optJSONObject("allTime")?.let { if (it.has("solved")) it.getLong("solved") else null },
                )
            }
        } catch (_: Exception) {
            null
        }

        private fun solve(json: JSONObject) = Solve(
            seconds = if (json.isNull("seconds")) null else json.getInt("seconds"),
            pieces = json.getInt("pieces"),
            puzzle = json.getString("puzzle"),
            brand = if (json.isNull("brand")) null else json.optString("brand"),
            player = json.getString("player"),
            country = if (json.isNull("country")) null else json.optString("country"),
            at = instant(json.optString("at", "")),
        )

        private fun instant(value: String): Instant? = try {
            OffsetDateTime.parse(value).toInstant()
        } catch (_: Exception) {
            null
        }
    }
}

object WidgetFormat {
    /** 31:43 or 1:02:03 */
    fun duration(seconds: Int): String {
        val hours = seconds / 3600
        val minutes = (seconds % 3600) / 60
        val rest = seconds % 60
        return if (hours > 0) "%d:%02d:%02d".format(hours, minutes, rest) else "%d:%02d".format(minutes, rest)
    }

    /** The flag of a two-letter country code followed by a space, nothing for anything else */
    fun flag(code: String?): String {
        if (code == null || code.length != 2 || !code.all { it in 'a'..'z' || it in 'A'..'Z' }) return ""
        val upper = code.uppercase()
        return String(Character.toChars(0x1F1E6 + (upper[0] - 'A'))) + String(Character.toChars(0x1F1E6 + (upper[1] - 'A'))) + " "
    }

    /** "2026-12" → "December" in the phone's language (stand-alone form: "prosinec", not "prosince"); null when unreadable */
    fun monthName(month: String, locale: java.util.Locale = java.util.Locale.getDefault()): String? = try {
        java.time.YearMonth.parse(month).month.getDisplayName(java.time.format.TextStyle.FULL_STANDALONE, locale)
            .replaceFirstChar { it.titlecase(locale) }
    } catch (_: Exception) {
        null
    }
}
