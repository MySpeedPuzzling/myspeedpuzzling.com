package com.myspeedpuzzling.app.widget

import org.json.JSONArray
import org.json.JSONObject
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime

/**
 * The payload of `/native/widget/me_v1.json` (src/Services/Native/NativeWidgetPersonal.php,
 * docs/features/mobile-apps/widget.md "Personal widget"): the player's own numbers and the newest results of the
 * puzzlers they follow. Version 1 only ever gains fields; every part the widget can live without is optional here
 * (progress and rating are null when the player opted out or has no rating yet).
 */
data class PersonalSnapshot(
    val refreshAfterSeconds: Long?,
    val playerName: String?,
    val month: Month,
    val progress: Progress?,
    val rating: Rating?,
    val following: List<Followed>,
    /** The "My puzzling" widget's numbers; null in a payload stored before the server sent them (it is fetched again) */
    val stats: Stats? = null,
) {
    /** The running month and year and the streak (src/Services/Native/NativeWidgetStats.php) */
    data class Stats(val month: Period, val year: Period, val streak: Streak?)

    /**
     * [key] = "2026-12" or "2026", the player's own month or year the numbers belong to. [activity] = the month's active
     * day numbers or the year's twelve solves per month; null without a membership.
     */
    data class Period(val key: String, val solved: Int, val pieces: Long, val seconds: Long, val activity: List<Int>?)

    /** Null without a membership and for a player who hides their streak */
    data class Streak(val current: Int, val longest: Int, val lastDay: LocalDate?)

    /** `month` = "2026-12" in the player's time zone */
    data class Month(val month: String?, val solved: Int)

    data class Progress(val level: Int, val xp: Long, val xpToNextLevel: Long?, val levelProgress: Float)

    data class Rating(val pieces: Int, val rating: Int, val rank: Int, val total: Int)

    /** A result of somebody the player follows: the names the server lets the player see (a pair/team: groupSize > names) */
    data class Followed(
        val players: List<String>,
        val groupSize: Int,
        val country: String?,
        val puzzle: String,
        val brand: String?,
        val pieces: Int,
        val seconds: Int?,
        val piecesPlaced: Int?,
        val firstTry: Boolean,
        val at: Instant?,
    ) {
        /** "Anna & Ben", "Anna & Ben +2" - the members not named are only counted */
        fun names(): String {
            val shown = players.take(2).joinToString(" & ")
            val more = groupSize - players.take(2).size
            return if (more > 0 && groupSize > 1) "$shown +$more" else shown
        }
    }

    companion object {
        /** Null for anything that is not a version 1 payload - the widget then keeps what it had */
        fun parse(json: String): PersonalSnapshot? = try {
            val root = JSONObject(json)
            if (root.getInt("version") != 1) {
                null
            } else {
                val month = root.getJSONObject("month")
                PersonalSnapshot(
                    refreshAfterSeconds = if (root.has("refreshAfterSeconds") && !root.isNull("refreshAfterSeconds")) root.getLong("refreshAfterSeconds") else null,
                    playerName = root.optJSONObject("player")?.let { if (it.isNull("name")) null else it.optString("name") },
                    month = Month(
                        month = if (month.isNull("month")) null else month.optString("month"),
                        solved = month.getInt("solved"),
                    ),
                    progress = root.optJSONObject("progress")?.let {
                        Progress(
                            level = it.getInt("level"),
                            xp = it.getLong("xp"),
                            xpToNextLevel = if (it.isNull("xpToNextLevel")) null else it.getLong("xpToNextLevel"),
                            levelProgress = it.optDouble("levelProgress", 0.0).toFloat().coerceIn(0f, 1f),
                        )
                    },
                    rating = root.optJSONObject("rating")?.let {
                        Rating(pieces = it.getInt("pieces"), rating = it.getInt("rating"), rank = it.getInt("rank"), total = it.getInt("total"))
                    },
                    following = root.optJSONArray("following")?.let(::followed) ?: emptyList(),
                    stats = root.optJSONObject("stats")?.let(::stats),
                )
            }
        } catch (_: Exception) {
            null
        }

        /** Null when unreadable: the widget waits for the next payload, the rest of this one stays usable */
        private fun stats(json: JSONObject): Stats? = try {
            Stats(
                month = period(json.getJSONObject("month"), "activeDays"),
                year = period(json.getJSONObject("year"), "perMonth"),
                streak = json.optJSONObject("streak")?.let {
                    Streak(
                        current = it.getInt("current"),
                        longest = it.getInt("longest"),
                        lastDay = if (it.isNull("lastDay")) null else LocalDate.parse(it.getString("lastDay")),
                    )
                },
            )
        } catch (_: Exception) {
            null
        }

        private fun period(json: JSONObject, activity: String) = Period(
            key = json.getString("key"),
            solved = json.getInt("solved"),
            pieces = json.getLong("pieces"),
            seconds = json.getLong("seconds"),
            activity = json.optJSONArray(activity)?.let { numbers -> (0 until numbers.length()).map { numbers.getInt(it) } },
        )

        private fun followed(array: JSONArray): List<Followed> = (0 until array.length()).mapNotNull { index ->
            try {
                val json = array.getJSONObject(index)
                val names = json.getJSONArray("players")
                Followed(
                    players = (0 until names.length()).map { names.getString(it) },
                    groupSize = json.optInt("groupSize", 1),
                    country = if (json.isNull("country")) null else json.optString("country"),
                    puzzle = json.getString("puzzle"),
                    brand = if (json.isNull("brand")) null else json.optString("brand"),
                    pieces = json.getInt("pieces"),
                    seconds = if (json.isNull("seconds")) null else json.getInt("seconds"),
                    piecesPlaced = if (!json.has("piecesPlaced") || json.isNull("piecesPlaced")) null else json.getInt("piecesPlaced"),
                    firstTry = json.optBoolean("firstTry", false),
                    at = try { OffsetDateTime.parse(json.optString("at", "")).toInstant() } catch (_: Exception) { null },
                ).takeIf { it.players.isNotEmpty() }
            } catch (_: Exception) {
                null
            }
        }
    }
}
