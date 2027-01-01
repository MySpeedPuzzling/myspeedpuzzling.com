<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Results\ActivityCalendarDay;

readonly final class GetPlayerActivityCalendar
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array<string, ActivityCalendarDay> Keyed by 'Y-m-d' string.
     * @throws PlayerNotFound
     */
    public function perDayInMonth(string $playerId, int $year, int $month): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        [$monthStart, $monthEnd] = $this->monthBounds($year, $month);
        // An unfinished result keeps its day active, but is not a solve; its time spent was puzzled (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');
        $secondsPuzzled = CountsAsSolve::secondsPuzzled('puzzle_solving_time');

        $query = <<<SQL
SELECT
    to_char(finished_at, 'YYYY-MM-DD') AS day,
    puzzling_type,
    COUNT(*) FILTER (WHERE {$countsAsSolve}) AS solve_count,
    COUNT(*) FILTER (WHERE first_attempt = true AND {$countsAsSolve}) AS first_attempt_count,
    COUNT(*) FILTER (WHERE NOT {$countsAsSolve}) AS unfinished_count,
    COALESCE(SUM({$secondsPuzzled}), 0) AS total_seconds
FROM puzzle_solving_time
WHERE
    finished_at IS NOT NULL
    -- Only a result that knows its day is on a day of the calendar, and has a weekday (date-precision.md)
    AND finished_at_precision IS NULL
    AND finished_at >= :dateFrom
    AND finished_at <= :dateTo
    AND suspicious = false
    AND (
        player_id = :playerId
        OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
    )
GROUP BY day, puzzling_type
SQL;

        /** @var list<array{day: string, puzzling_type: string, solve_count: int|string, first_attempt_count: int|string, unfinished_count: int|string, total_seconds: int|string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'playerId' => $playerId,
            'dateFrom' => $monthStart->format('Y-m-d H:i:s'),
            'dateTo' => $monthEnd->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        /** @var array<string, array{solo: int, duo: int, team: int, firstAttempt: int, seconds: int, unfinished: int}> $byDay */
        $byDay = [];

        foreach ($rows as $row) {
            $day = $row['day'];

            if (isset($byDay[$day]) === false) {
                $byDay[$day] = ['solo' => 0, 'duo' => 0, 'team' => 0, 'firstAttempt' => 0, 'seconds' => 0, 'unfinished' => 0];
            }

            $byDay[$day]['unfinished'] += (int) $row['unfinished_count'];

            $count = (int) $row['solve_count'];
            $byDay[$day][$row['puzzling_type']] = ($byDay[$day][$row['puzzling_type']] ?? 0) + $count;
            $byDay[$day]['firstAttempt'] += (int) $row['first_attempt_count'];
            $byDay[$day]['seconds'] += (int) $row['total_seconds'];
        }

        $result = [];

        foreach ($byDay as $day => $counts) {
            $result[$day] = new ActivityCalendarDay(
                date: new DateTimeImmutable($day),
                soloCount: $counts['solo'],
                duoCount: $counts['duo'],
                teamCount: $counts['team'],
                firstAttemptCount: $counts['firstAttempt'],
                totalSeconds: $counts['seconds'],
                unfinishedCount: $counts['unfinished'],
            );
        }

        ksort($result);

        return $result;
    }

    /**
     * @return list<string> Sorted ascending list of unique 'Y-m-d' strings the player was active within the given month.
     * @throws PlayerNotFound
     */
    public function activeDaysInMonth(string $playerId, int $year, int $month): array
    {
        [$monthStart, $monthEnd] = $this->monthBounds($year, $month);

        return $this->activeDaysBetween($playerId, $monthStart, $monthEnd);
    }

    /**
     * The active days of a whole year - the same rule as the calendar's months, so "Puzzled" (GetYearRecapFacts) never
     * disagrees with the profile calendar.
     *
     * @return list<string> Sorted ascending list of unique 'Y-m-d' strings the player was active within the given year.
     * @throws PlayerNotFound
     */
    public function activeDaysInYear(string $playerId, int $year): array
    {
        $yearStart = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));

        return $this->activeDaysBetween($playerId, $yearStart, $yearStart->modify('last day of december')->setTime(23, 59, 59));
    }

    /**
     * Every active day up to the given one - the same rule as the calendar's months, for a streak that is not cut at a
     * month's start (the apps' "My puzzling" widget, NativeWidgetStats).
     *
     * @return list<string> Sorted ascending list of unique 'Y-m-d' strings the player was active.
     * @throws PlayerNotFound
     */
    public function activeDaysUntil(string $playerId, DateTimeImmutable $until): array
    {
        return $this->activeDaysBetween($playerId, new DateTimeImmutable('2000-01-01 00:00:00'), $until);
    }

    /**
     * @return list<string>
     * @throws PlayerNotFound
     */
    private function activeDaysBetween(string $playerId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $query = <<<SQL
SELECT DISTINCT to_char(finished_at, 'YYYY-MM-DD') AS day
FROM puzzle_solving_time
WHERE
    finished_at IS NOT NULL
    -- Only a result that knows its day is on a day of the calendar, and has a weekday (date-precision.md)
    AND finished_at_precision IS NULL
    AND finished_at >= :dateFrom
    AND finished_at <= :dateTo
    AND suspicious = false
    AND (
        player_id = :playerId
        OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
    )
ORDER BY day ASC
SQL;

        /** @var list<array{day: string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'playerId' => $playerId,
            'dateFrom' => $from->format('Y-m-d H:i:s'),
            'dateTo' => $to->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        return array_map(static fn (array $row): string => $row['day'], $rows);
    }

    /**
     * @return array<int, int> Keys 0-6 (Mon=0 .. Sun=6), values = solve count within the given month. All 7 keys present.
     * @throws PlayerNotFound
     */
    public function dayOfWeekBucketsInMonth(string $playerId, int $year, int $month): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        [$monthStart, $monthEnd] = $this->monthBounds($year, $month);
        // Solves per weekday - an unfinished result is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');

        $query = <<<SQL
SELECT
    EXTRACT(ISODOW FROM finished_at)::int AS iso_dow,
    COUNT(*) AS solve_count
FROM puzzle_solving_time
WHERE
    finished_at IS NOT NULL
    -- Only a result that knows its day is on a day of the calendar, and has a weekday (date-precision.md)
    AND finished_at_precision IS NULL
    AND finished_at >= :dateFrom
    AND finished_at <= :dateTo
    AND suspicious = false
    AND {$countsAsSolve}
    AND (
        player_id = :playerId
        OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
    )
GROUP BY iso_dow
SQL;

        /** @var list<array{iso_dow: int, solve_count: int|string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'playerId' => $playerId,
            'dateFrom' => $monthStart->format('Y-m-d H:i:s'),
            'dateTo' => $monthEnd->format('Y-m-d H:i:s'),
        ])->fetchAllAssociative();

        $buckets = array_fill(0, 7, 0);

        foreach ($rows as $row) {
            // Postgres ISODOW returns 1 (Mon) – 7 (Sun); normalise to 0 (Mon) – 6 (Sun).
            $buckets[(int) $row['iso_dow'] - 1] = (int) $row['solve_count'];
        }

        return $buckets;
    }

    /**
     * `tracked_at` is a moment in UTC: its hour and its month are read on the player's own clock - by the zone's name, so a
     * day of changing clocks is right too. In PHP: Postgres has a list of zones of its own and fails on one it does not know.
     *
     * @param DateTimeZone $zone of the player the calendar is about (GetPlayerTimezone), not of who looks at it
     * @return array<int, int> Keys 0-23 (hour of tracked_at in the zone), values = tracking count within the given month there. All 24 keys present.
     * @throws PlayerNotFound
     */
    public function hourOfDayBucketsInMonth(string $playerId, int $year, int $month, DateTimeZone $zone): array
    {
        if (Uuid::isValid($playerId) === false) {
            throw new PlayerNotFound();
        }

        $utc = new DateTimeZone('UTC');
        $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $zone);
        $nextMonthStart = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00 +1 month', $year, $month), $zone);

        // `tracked_at` (auto-set at insert) is the honest "when did the user log this?" signal;
        // the hour portion of `finished_at` is unreliable because the UI only lets users pick a date.
        // A result from a spreadsheet import has no hour: its `tracked_at` is noon of the solve day by construction
        // (docs/features/data-import/adding.md "Readers of the hour") - left out, or every import would be a noon peak.
        // So is "Mark as solved" (`bulk`): a backlog logged in one go would be one peak at the hour it was marked - and so
        // are official times of an event saved together (`official_entry`)
        // An unfinished result is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('puzzle_solving_time');
        $query = <<<SQL
SELECT tracked_at
FROM puzzle_solving_time
WHERE
    tracked_at >= :from
    AND tracked_at < :until
    AND suspicious = false
    AND (created_via IS NULL OR created_via NOT IN ('spreadsheet_import', 'bulk', 'official_entry'))
    AND {$countsAsSolve}
    AND (
        player_id = :playerId
        OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:playerId AS UUID)))
    )
SQL;

        /** @var list<string> $moments */
        $moments = $this->database->executeQuery($query, [
            'playerId' => $playerId,
            'from' => $monthStart->setTimezone($utc)->format('Y-m-d H:i:s'),
            'until' => $nextMonthStart->setTimezone($utc)->format('Y-m-d H:i:s'),
        ])->fetchFirstColumn();

        $buckets = array_fill(0, 24, 0);

        foreach ($moments as $moment) {
            $buckets[(int) new DateTimeImmutable($moment, $utc)->setTimezone($zone)->format('G')]++;
        }

        return $buckets;
    }

    /**
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    private function monthBounds(int $year, int $month): array
    {
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month));
        $end = $start->modify('last day of this month')->setTime(23, 59, 59);

        return [$start, $end];
    }
}
