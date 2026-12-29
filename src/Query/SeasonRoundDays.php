<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\RoundDay;

/**
 * The days of an event that lasts a whole season (a league's event: one night a week or a month, February to November) -
 * for the lists that ask "is it live today?" of the event's declared days (docs/features/events-page/README.md "Dates"):
 * the add-time picker, its series and API v1. Such an event is live on its rounds' days only, as on the events page
 * (OccurrenceDates), never for the months between them.
 *
 * A season = declared for more than OccurrenceDates::LONG_SPAN_DAYS **and** its rounds more than that apart. Every other
 * event (a weekend, a long event with one opening round, none at all) keeps its declared days.
 *
 * One LEFT JOIN LATERAL, columns on the alias: first_round_at (every event's first round, NULL without rounds), is_season,
 * last_day (the latest round day up to today), next_day (the first from today on), on_today (a round is on). Days are the
 * rounds' local days (SeriesEditionMatch::sqlRoundLocalDay()), the ones pages write; `$today` is the UTC date, so an
 * American evening round is on until the end of the UTC day it starts on. A round whose day is not known yet is its whole
 * week (RoundDay).
 */
final readonly class SeasonRoundDays
{
    /**
     * @param string $competition the alias of `competition`
     * @param string $today an SQL value holding today's date
     */
    public static function sqlJoin(string $alias, string $competition, string $today): string
    {
        $longSpan = OccurrenceDates::LONG_SPAN_DAYS;
        $localDay = SeriesEditionMatch::sqlRoundLocalDay('cr');
        $latestStart = RoundDay::sqlLatestStart('cr');
        $moreDays = RoundDay::DAYS_OF_WEEK - 1;

        return <<<SQL
LEFT JOIN LATERAL (
    SELECT MIN(rd.starts_at) AS first_round_at,
        COALESCE(
            CAST({$competition}.date_to AS DATE) - CAST({$competition}.date_from AS DATE) > {$longSpan}
                AND MAX(rd.day_to) - MIN(rd.day_from) > {$longSpan},
            false
        ) AS is_season,
        MAX(LEAST(rd.day_to, CAST({$today} AS DATE))) FILTER (WHERE rd.day_from <= CAST({$today} AS DATE)) AS last_day,
        MIN(GREATEST(rd.day_from, CAST({$today} AS DATE))) FILTER (WHERE rd.day_to >= CAST({$today} AS DATE)) AS next_day,
        COALESCE(bool_or(CAST({$today} AS DATE) BETWEEN rd.day_from AND GREATEST(rd.day_to, rd.utc_day)), false) AS on_today
    FROM (
        SELECT cr.starts_at,
            {$localDay} AS day_from,
            {$localDay} + CASE WHEN cr.day_known THEN 0 ELSE {$moreDays} END AS day_to,
            CAST({$latestStart} AS DATE) AS utc_day
        FROM competition_round cr
        WHERE cr.competition_id = {$competition}.id
    ) rd
) {$alias} ON true
SQL;
    }

    /**
     * Whether a season is live today: a round's day, or a day between two rounds of one session (OccurrenceDates - a
     * Friday and a Sunday round)
     */
    public static function sqlIsLive(string $alias): string
    {
        return sprintf('(%1$s.on_today OR COALESCE(%1$s.next_day - %1$s.last_day <= %2$d, false))', $alias, OccurrenceDates::SESSION_GAP_DAYS);
    }
}
