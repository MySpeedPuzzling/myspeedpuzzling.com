package com.myspeedpuzzling.app.widget

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth

/** What one "My puzzling" widget shows, chosen in StatsWidgetConfigActivity and kept in that widget's Glance state */
enum class StatsPeriod(val key: String) {
    MONTH("month"),
    YEAR("year");

    companion object {
        fun fromKey(key: String?): StatsPeriod = entries.firstOrNull { it.key == key } ?: MONTH
    }
}

/**
 * The numbers of one "My puzzling" widget (docs/features/mobile-apps/widget.md "My puzzling") - pure, StatsViewTest.
 * The period is named by the payload's key, never by the phone's clock: a payload from last month is last month's.
 */
class StatsView private constructor(
    val period: StatsPeriod,
    val key: String,
    val solved: Int,
    val pieces: Long,
    val seconds: Long,
    /** The month's active days or the year's solves per month; null = not a member: no calendar, no bars */
    val activity: List<Int>?,
    /** The running streak, 0 = none is running */
    val streak: Int,
    /** The longest streak, 0 = none yet, not a member or hidden by the player: nothing about a streak is said */
    val longest: Int,
) {
    /** Nothing in the period yet - an unfinished puzzle's pieces and time count too */
    val empty: Boolean get() = solved == 0 && pieces == 0L && seconds == 0L

    companion object {
        fun of(stats: PersonalSnapshot.Stats, period: StatsPeriod, deviceToday: LocalDate): StatsView {
            val numbers = if (period == StatsPeriod.MONTH) stats.month else stats.year
            return StatsView(
                period = period,
                key = numbers.key,
                solved = numbers.solved,
                pieces = numbers.pieces,
                seconds = numbers.seconds,
                activity = numbers.activity,
                streak = runningStreak(stats.streak, deviceToday),
                longest = stats.streak?.longest ?: 0,
            )
        }

        /** A phone without a network over midnight: the streak is over once the last active day is before yesterday */
        fun runningStreak(streak: PersonalSnapshot.Streak?, deviceToday: LocalDate): Int {
            val lastDay = streak?.lastDay ?: return 0
            return if (lastDay.isBefore(deviceToday.minusDays(1))) 0 else streak.current
        }
    }
}

/** How much of it fits a size (dp) - the same things in the same order, a bigger widget only adds (StatsLayoutTest) */
enum class StatsLayout {
    /** One low row: solved + the running streak; from [WIDE] pieces and time too */
    LINE,

    /** 2×2 and taller: the number, then cards for what fits under it */
    NARROW,

    /** 4×2: the number beside pieces and time, the month's days or the year's bars under them */
    WIDE_LOW,

    /** 4×3 and 4×4: the same with the whole calendar or the labelled bars */
    WIDE_TALL;

    companion object {
        const val WIDE = 250
        const val LINE_HEIGHT = 110
        const val TALL = 280

        fun of(width: Float, height: Float): StatsLayout = when {
            height < LINE_HEIGHT -> LINE
            width < WIDE -> NARROW
            height < TALL -> WIDE_LOW
            else -> WIDE_TALL
        }
    }
}

/** The month as a calendar page: where each day stands, weeks starting on the phone's first day of the week */
class MonthGrid(month: YearMonth, val firstDayOfWeek: DayOfWeek) {
    val days: Int = month.lengthOfMonth()
    private val offset = Math.floorMod(month.atDay(1).dayOfWeek.value - firstDayOfWeek.value, 7)
    val weeks: Int = (offset + days + 6) / 7

    /** Column and row (from 0) of a day of the month (from 1) */
    fun column(day: Int): Int = (offset + day - 1) % 7
    fun row(day: Int): Int = (offset + day - 1) / 7
    fun weekday(column: Int): DayOfWeek = firstDayOfWeek.plus(column.toLong())
}

/**
 * The size (sp) at which a text fits its room. The phone's large font makes the numbers larger up to [MAX_SCALE]: from
 * there the widget's height is the limit.
 */
object StatsTextSize {
    private const val MAX_SCALE = 1.15f

    /** As it is seen (dp), whatever the phone's font size */
    private const val MIN = 8f

    /** The launcher's font may be a little wider than the one measured with */
    private const val SLACK = 1.04f

    /** [emWidth] = the text's width at size 1, [room] in dp, [max] the size it has when there is room enough */
    fun fitting(emWidth: Float, room: Float, max: Float, fontScale: Float): Float {
        val wanted = max * minOf(1f, MAX_SCALE / fontScale)
        if (emWidth <= 0f) return wanted
        return (room / (emWidth * fontScale * SLACK)).coerceIn(minOf(MIN / fontScale, wanted), wanted)
    }
}
