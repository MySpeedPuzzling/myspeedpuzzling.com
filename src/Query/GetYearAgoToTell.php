<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\YearAgoToTell;
use SpeedPuzzling\Web\Services\YearAgoRules;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\QuietNotice;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;

/**
 * Who is reminded of which result today (docs/features/quiet-notices.md "A year ago today").
 *
 * Once a week at most, and then of the nicest day of the seven that begin today: whoever has a result for every day of the year is not
 * told of the first one that comes. The day of a result is what the player typed (`finished_at`, as on their calendar) - never when it
 * was tracked, or an imported spreadsheet would come back on the anniversary of its import.
 */
readonly final class GetYearAgoToTell
{
    /** Looked at in this one hour of theirs: nothing of it changes later in the day */
    public const int HOUR = 10;

    private const int DAYS_AHEAD = 6;

    private const int PORTION = 200;

    /** Seven days less half a day: the hour above moves with summer time */
    private const string A_WEEK = '156 hours';

    public function __construct(
        private Connection $database,
        private YearAgoRules $yearAgoRules,
    ) {
    }

    /**
     * Read one portion after the other, as they are asked for: no statement holds the results of thousands of people
     *
     * @param positive-int $people
     *
     * @return iterable<non-empty-list<YearAgoToTell>> only portions with somebody to tell
     */
    public function inPortions(DateTimeImmutable $now, int $people = self::PORTION): iterable
    {
        foreach (array_chunk($this->today($now), $people, true) as $days) {
            $readers = $this->of($days);

            if ($readers !== []) {
                yield $readers;
            }
        }
    }

    /**
     * @param array<string, string> $days their today, by the reader's id
     *
     * @return list<YearAgoToTell>
     */
    private function of(array $days): array
    {
        $isNice = $this->yearAgoRules->sqlIsNiceFor('pst', 'puzzle', 'asked.reader_id');
        $columns = 'result.id, result.puzzle_id, result.player_id, result.team, result.finished_at, result.finished_at_precision, result.suspicious, result.pieces_placed, result.relay_result_id, '
            . 'result.finished_puzzle_photo, result.first_attempt, result.pieces_count_snapshot, result.competition_id, result.competition_round_id, result.competition_series_id';
        $daysAhead = self::DAYS_AHEAD;

        /** @var list<array{reader_id: string, time_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH asked AS MATERIALIZED (
    SELECT reader_id, today FROM unnest(CAST(:readers AS UUID[]), CAST(:days AS DATE[])) AS asked(reader_id, today)
), own AS (
    SELECT asked.reader_id, asked.today, pst.*,
        COALESCE(pst.pieces_count_snapshot, puzzle.pieces_count) AS pieces,
        pst.finished_at = MIN(pst.finished_at) OVER (PARTITION BY asked.reader_id) AS is_first
    FROM asked
    CROSS JOIN LATERAL (
        SELECT {$columns}
        FROM puzzle_solving_time result
        WHERE result.player_id = asked.reader_id
        UNION ALL
        SELECT {$columns}
        FROM puzzle_solving_time result
        WHERE (result.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', asked.reader_id))
            AND result.player_id IS DISTINCT FROM asked.reader_id
    ) pst
    INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
    WHERE {$isNice}
), coming AS (
    SELECT own.reader_id, own.id AS time_id, own.finished_at, ahead.days,
        CASE
            WHEN own.is_first THEN 5
            WHEN own.competition_id IS NOT NULL OR own.competition_round_id IS NOT NULL OR own.competition_series_id IS NOT NULL THEN 4
            WHEN own.finished_puzzle_photo IS NOT NULL THEN 3
            WHEN own.pieces >= 1000 THEN 2
            WHEN own.first_attempt THEN 1
            ELSE 0
        END AS niceness
    FROM own
    CROSS JOIN generate_series(0, {$daysAhead}) AS ahead(days)
    WHERE to_char(own.finished_at, 'MM-DD') = to_char(own.today + ahead.days, 'MM-DD')
        AND EXTRACT(YEAR FROM own.finished_at) < EXTRACT(YEAR FROM own.today + ahead.days)
        -- Each result once: next year it is another one's turn
        AND NOT EXISTS (
            SELECT 1 FROM notification told
            WHERE told.player_id = own.reader_id AND told.type = :told AND told.target_solving_time_id = own.id
        )
), nicest AS (
    -- As nice as a later one: today. Of one day: the latest year
    SELECT DISTINCT ON (coming.reader_id) coming.reader_id, coming.time_id, coming.days
    FROM coming
    WHERE coming.niceness > 0
    ORDER BY coming.reader_id, coming.niceness DESC, coming.days, coming.finished_at DESC, coming.time_id
)
SELECT nicest.reader_id, nicest.time_id
FROM nicest
WHERE nicest.days = 0
ORDER BY nicest.reader_id
SQL,
            [
                'readers' => '{' . implode(',', array_keys($days)) . '}',
                'days' => '{' . implode(',', $days) . '}',
                'told' => NotificationType::YearAgo->value,
            ],
        );

        return array_map(static fn (array $row): YearAgoToTell => new YearAgoToTell($row['reader_id'], $row['time_id']), $rows);
    }

    /**
     * Whoever said yes, was not told within a week and is in the hour now
     *
     * @param null|list<string> $readerIds only these
     *
     * @return array<string, string> their today, by the reader's id
     */
    public function today(DateTimeImmutable $now, null|array $readerIds = null): array
    {
        $onlyThese = $readerIds === null ? '' : 'AND answer.player_id = ANY(CAST(:readers AS UUID[]))';
        $utc = new DateTimeZone('UTC');

        /** @var list<array{player_id: string, timezone: null|string, country: null|string, answered_at: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT answer.player_id, player.timezone, player.country, answer.answered_at
FROM quiet_notice_answer answer
INNER JOIN player ON player.id = answer.player_id
WHERE answer.notice = :notice
    AND answer.is_on = true
    {$onlyThese}
    AND NOT EXISTS (
        SELECT 1 FROM notification told
        WHERE told.player_id = answer.player_id AND told.type = :told AND told.notified_at > :toldAfter
    )
ORDER BY answer.player_id
SQL,
            [
                'notice' => QuietNotice::YearAgo->value,
                'told' => NotificationType::YearAgo->value,
                'toldAfter' => $now->setTimezone($utc)->modify('-' . self::A_WEEK)->format('Y-m-d H:i:s'),
            ] + ($readerIds === null ? [] : ['readers' => '{' . implode(',', $readerIds) . '}']),
        );

        $days = [];

        foreach ($rows as $row) {
            $there = $now->setTimezone(TimezoneIdentifier::daysOf($row['timezone'], $row['country']));
            $today = $there->format('Y-m-d');

            // "Next time" is not the same morning
            if ((int) $there->format('G') === self::HOUR && new DateTimeImmutable($row['answered_at'], $utc)->setTimezone($there->getTimezone())->format('Y-m-d') < $today) {
                $days[$row['player_id']] = $today;
            }
        }

        return $days;
    }
}
