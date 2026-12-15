package com.myspeedpuzzling.app.widget

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth
import java.time.ZoneId
import java.time.ZonedDateTime

/** The "My puzzling" widget: `stats` of me_v1.json (NativeWidgetStats.php), the streak over midnight, the layout per size */
class StatsViewTest {
    private val member = """
        "stats": {"today": "2026-12-15",
          "month": {"key": "2026-12", "solved": 14, "pieces": 7500, "seconds": 61234, "activeDays": [1, 2, 14]},
          "year": {"key": "2026", "solved": 188, "pieces": 94000, "seconds": 812345, "perMonth": [12, 9, 20, 11, 15, 18, 14, 16, 22, 19, 18, 14]},
          "streak": {"current": 5, "longest": 12, "lastDay": "2026-12-14"}}
    """
    private val notMember = """
        "stats": {"today": "2026-12-15",
          "month": {"key": "2026-12", "solved": 0, "pieces": 0, "seconds": 0, "activeDays": null},
          "year": {"key": "2026", "solved": 3, "pieces": 1500, "seconds": 0, "perMonth": null},
          "streak": null}
    """

    private fun payload(stats: String?) = """{"version": 1, "month": {"month": "2026-12", "solved": 14}${stats?.let { ", $it" } ?: ""}}"""

    private fun view(stats: String, period: StatsPeriod, today: String = "2026-12-15") =
        StatsView.of(PersonalSnapshot.parse(payload(stats))!!.stats!!, period, LocalDate.parse(today))

    @Test
    fun aMembersMonthAndYear() {
        val month = view(member, StatsPeriod.MONTH)
        assertEquals("2026-12", month.key)
        assertEquals(14, month.solved)
        assertEquals(7500L to 61234L, month.pieces to month.seconds)
        assertEquals(listOf(1, 2, 14), month.activity)
        assertEquals(5 to 12, month.streak to month.longest)

        val year = view(member, StatsPeriod.YEAR)
        assertEquals("2026", year.key)
        assertEquals(188, year.solved)
        assertEquals(12, year.activity?.size)
        assertEquals(5, year.streak)
    }

    @Test
    fun withoutAMembershipThereIsNoStreakAndNoCalendar() {
        val month = view(notMember, StatsPeriod.MONTH)
        assertNull(month.activity)
        assertEquals(0 to 0, month.streak to month.longest)
        assertTrue(month.empty)
        assertFalse(view(notMember, StatsPeriod.YEAR).empty)
    }

    @Test
    fun aPayloadFromBeforeTheStatisticsStaysUsable() {
        val old = PersonalSnapshot.parse(payload(null))
        assertNotNull(old)
        assertNull(old!!.stats)
        assertNull(PersonalSnapshot.parse(payload("\"stats\": {\"month\": {}}"))!!.stats)
    }

    /** Offline since the 14th: yesterday's streak runs through the 15th and is over on the 16th; the longest stays */
    @Test
    fun theStreakEndsByItselfAtMidnight() {
        assertEquals(5, view(member, StatsPeriod.MONTH, today = "2026-12-14").streak)
        assertEquals(5, view(member, StatsPeriod.MONTH, today = "2026-12-15").streak)
        val over = view(member, StatsPeriod.MONTH, today = "2026-12-16")
        assertEquals(0 to 12, over.streak to over.longest)
        // West of UTC an evening's result stands on the next day already
        assertEquals(5, view(member, StatsPeriod.MONTH, today = "2026-12-13").streak)
    }

    @Test
    fun theNextDrawingIsAMinuteIntoTheNextDay() {
        val prague = ZoneId.of("Europe/Prague")
        assertEquals(60L + 3600, WidgetMidnightWorker.secondsToNextDay(ZonedDateTime.of(2026, 12, 15, 23, 0, 0, 0, prague)))
        assertEquals(60L + 24 * 3600, WidgetMidnightWorker.secondsToNextDay(ZonedDateTime.of(2026, 12, 15, 0, 0, 0, 0, prague)))
        // The clocks go back on 25 October 2026: that day has 25 hours
        assertEquals(60L + 25 * 3600, WidgetMidnightWorker.secondsToNextDay(ZonedDateTime.of(2026, 10, 25, 0, 0, 0, 0, prague)))
    }

    @Test
    fun anUnknownPeriodIsTheMonth() {
        assertEquals(StatsPeriod.YEAR, StatsPeriod.fromKey("year"))
        assertEquals(StatsPeriod.MONTH, StatsPeriod.fromKey(null))
        assertEquals(StatsPeriod.MONTH, StatsPeriod.fromKey("decade"))
    }

    /** The address both apps and the server agreed on (widget.md "The tap") - and nothing but the named values */
    @Test
    fun theTapOpensTheStatisticsPageInThePeriodShown() {
        assertEquals("/native/widget/open?show=me&period=month", CommunityWidgetIntents.openPath("me", "month"))
        assertEquals("/native/widget/open?show=me&period=year", CommunityWidgetIntents.openPath("me", "year"))
        assertEquals("/native/widget/open?show=me", CommunityWidgetIntents.openPath("me", "https://example.org"))
        assertEquals("/native/widget/open?show=following", CommunityWidgetIntents.openPath("following", "month"))
        assertEquals("/native/widget/open", CommunityWidgetIntents.openPath("something&else=1", "month"))
    }

    @Test
    fun theLayoutFollowsTheSize() {
        assertEquals(StatsLayout.LINE, StatsLayout.of(160f, 90f))
        assertEquals(StatsLayout.LINE, StatsLayout.of(340f, 90f))
        assertEquals(StatsLayout.NARROW, StatsLayout.of(160f, 200f))
        assertEquals(StatsLayout.NARROW, StatsLayout.of(160f, 420f))
        assertEquals(StatsLayout.WIDE_LOW, StatsLayout.of(340f, 200f))
        assertEquals(StatsLayout.WIDE_TALL, StatsLayout.of(340f, 420f))
    }

    @Test
    fun theCalendarStartsOnThePhonesFirstDayOfTheWeek() {
        // 1 December 2026 is a Tuesday
        val monday = MonthGrid(YearMonth.of(2026, 12), DayOfWeek.MONDAY)
        assertEquals(1 to 0, monday.column(1) to monday.row(1))
        assertEquals(3 to 4, monday.column(31) to monday.row(31))
        assertEquals(5, monday.weeks)
        assertEquals(DayOfWeek.SUNDAY, monday.weekday(6))

        val sunday = MonthGrid(YearMonth.of(2026, 12), DayOfWeek.SUNDAY)
        assertEquals(2 to 0, sunday.column(1) to sunday.row(1))
        assertEquals(DayOfWeek.SUNDAY, sunday.weekday(0))
        // A month over six weeks and one of exactly four
        assertEquals(6, MonthGrid(YearMonth.of(2026, 8), DayOfWeek.MONDAY).weeks)
        assertEquals(4, MonthGrid(YearMonth.of(2027, 2), DayOfWeek.MONDAY).weeks)
    }

    @Test
    fun aTextShrinksToItsRoomAtEveryFontSizeOfThePhone() {
        assertEquals(56f, StatsTextSize.fitting(1.2f, 130f, 56f, 1f), 0.01f)
        assertEquals(130f / (4f * 1.04f), StatsTextSize.fitting(4f, 130f, 56f, 1f), 0.01f)
        // A long text stops at a readable size; under Android's largest font the wanted size is already smaller
        assertEquals(8f, StatsTextSize.fitting(40f, 100f, 13f, 1f), 0.01f)
        for (scale in listOf(0.85f, 1f, 1.15f, 1.3f, 1.5f, 1.8f, 2f)) {
            for (max in listOf(10f, 11f, 13f, 64f)) {
                val size = StatsTextSize.fitting(6f, 100f, max, scale)
                assertTrue("$max at $scale: $size", size > 0f && size <= max)
            }
        }
    }
}
