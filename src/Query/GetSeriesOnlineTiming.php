<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\SeriesOnlineTimingDate;
use SpeedPuzzling\Web\Results\SeriesOnlineTimingRound;
use SpeedPuzzling\Web\Value\OnlineSeasonRound;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The coming dates of a series with their rounds and what "Online timing for all dates" does with each
 * (OnlineSeasonRound) - for its organisers (COMPETITION_SERIES_EDIT), drafts included: a season is set up before it is
 * published. One statement for any number of dates. A date comes while one of its rounds has not started, or while it has
 * no rounds and its day is not over.
 */
readonly final class GetSeriesOnlineTiming
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $sentRoundIds the rounds a form sent: their dates are read too, also one that began meanwhile
     *
     * @return list<SeriesOnlineTimingDate> by day, the undated last
     */
    public function comingDates(string $seriesId, array $sentRoundIds = []): array
    {
        if (Uuid::isValid($seriesId) === false) {
            return [];
        }

        $latestStart = RoundDay::sqlLatestStart('coming');
        $query = <<<SQL
SELECT
    c.id AS competition_id,
    c.name AS competition_name,
    c.is_draft,
    c.date_from,
    c.location_country_code,
    cs.location_country_code AS series_country_code,
    cs.is_online,
    cr.id AS round_id,
    cr.name AS round_name,
    cr.starts_at,
    cr.timezone,
    cr.start_time_known,
    cr.day_known,
    cr.category,
    cr.puzzle_format,
    cr.minutes_limit,
    cr.stopwatch_status,
    cr.stopwatch_started_at,
    cr.stopwatch_stopped_at,
    online.id IS NOT NULL AS uses_online_timing
FROM competition c
JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN competition_round cr ON cr.competition_id = c.id
LEFT JOIN online_round online ON online.round_id = cr.id
WHERE c.series_id = :seriesId
    AND (
        EXISTS (SELECT 1 FROM competition_round coming WHERE coming.competition_id = c.id AND ({$latestStart} > :now OR coming.id::text IN (:sent)))
        OR (cr.id IS NULL AND (c.date_from IS NULL OR c.date_from >= :today))
    )
ORDER BY COALESCE(MIN(cr.starts_at) OVER (PARTITION BY c.id), c.date_from) NULLS LAST, c.id, cr.starts_at, cr.id
SQL;

        $now = $this->clock->now();
        $utc = new DateTimeZone('UTC');

        /** @var list<array{
         *     competition_id: string, competition_name: string, is_draft: bool, date_from: null|string,
         *     location_country_code: null|string, series_country_code: null|string, is_online: bool,
         *     round_id: null|string, round_name: string, starts_at: string, timezone: null|string, start_time_known: bool,
         *     day_known: bool, category: string, puzzle_format: string, minutes_limit: null|int, stopwatch_status: null|string,
         *     stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, uses_online_timing: bool,
         * }> $rows
         */
        $rows = $this->database->executeQuery($query, [
            'seriesId' => $seriesId,
            'now' => $now->setTimezone($utc)->format('Y-m-d H:i:s'),
            'today' => $now->setTimezone($utc)->format('Y-m-d'),
            // Never an empty list - `IN ()` is no SQL
            'sent' => $sentRoundIds !== [] ? array_map(strtolower(...), $sentRoundIds) : [''],
        ], ['sent' => ArrayParameterType::STRING])->fetchAllAssociative();

        /** @var array<string, list<SeriesOnlineTimingRound>> $rounds */
        $rounds = [];
        $dates = [];

        foreach ($rows as $row) {
            $dates[$row['competition_id']] = $row;
            $rounds[$row['competition_id']] ??= [];

            if ($row['round_id'] === null) {
                continue;
            }

            $startsAt = new DateTimeImmutable($row['starts_at'], $utc);
            $category = RoundCategory::from($row['category']);
            $rounds[$row['competition_id']][] = new SeriesOnlineTimingRound(
                id: $row['round_id'],
                name: $row['round_name'],
                startsAt: $startsAt,
                timezone: RoundTimezone::resolve($row['timezone'], $row['location_country_code'], $row['series_country_code']),
                startTimeKnown: $row['start_time_known'],
                dayKnown: $row['day_known'],
                category: $category,
                minutesLimit: $row['minutes_limit'],
                state: OnlineSeasonRound::of(
                    usesOnlineTiming: $row['uses_online_timing'],
                    clock: RoundClock::fromStopwatch(
                        $row['stopwatch_status'],
                        $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at'], $utc) : null,
                        $row['stopwatch_stopped_at'] !== null ? new DateTimeImmutable($row['stopwatch_stopped_at'], $utc) : null,
                        $row['minutes_limit'] ?? 0,
                        $now,
                    ),
                    latestStart: RoundDay::latestStart($startsAt, $row['day_known']),
                    availability: OnlineTimingAvailability::of($row['is_online'], $category, RoundPuzzleFormat::from($row['puzzle_format']), $row['minutes_limit'] !== null),
                    now: $now,
                ),
            );
        }

        return array_values(array_map(static function (array $row) use ($rounds, $utc): SeriesOnlineTimingDate {
            $first = $rounds[$row['competition_id']][0] ?? null;
            $day = $first !== null ? RoundTimezone::toLocal($first->startsAt, $first->timezone)->format('Y-m-d') : $row['date_from'];

            return new SeriesOnlineTimingDate(
                competitionId: $row['competition_id'],
                name: $row['competition_name'],
                isDraft: $row['is_draft'],
                day: $day !== null ? new DateTimeImmutable($day, $utc) : null,
                dayKnown: $first === null || $first->dayKnown,
                rounds: $rounds[$row['competition_id']],
            );
        }, $dates));
    }
}
