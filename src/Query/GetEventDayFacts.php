<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * What the add/edit form's "When was it?" suggestion reads about an event and a puzzle (EventDayHint,
 * docs/features/event-day-hint.md): the rounds that used the puzzle, the event's own days, and the day most other
 * players' results there carry. Only publicly visible events and series, only revealed round puzzles - the answer never
 * tells which round still keeps a puzzle secret.
 */
readonly final class GetEventDayFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The publicly visible competition's name and its dates as stored (Y-m-d, either may be null); null for a
     * competition that is not publicly visible
     *
     * @return null|array{name: string, date_from: null|string, date_to: null|string}
     */
    public function competition(string $competitionId): null|array
    {
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        /** @var false|array{name: string, date_from: null|string, date_to: null|string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT c.name, CAST(CAST(c.date_from AS DATE) AS VARCHAR) AS date_from, CAST(CAST(c.date_to AS DATE) AS VARCHAR) AS date_to
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
WHERE c.id = :competitionId
  AND {$visible}
SQL,
            ['competitionId' => $competitionId],
        );

        return $row === false ? null : $row;
    }

    /**
     * Every round of the competition - its start (UTC), zone and whether the start time is known - for the event's day
     * span (whichever puzzles they hold)
     *
     * @return list<array{starts_at: string, timezone: null|string, start_time_known: bool}>
     */
    public function roundStarts(string $competitionId): array
    {
        /** @var list<array{starts_at: string, timezone: null|string, start_time_known: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(
            // A round whose day is not known yet has no day to offer (RoundDay)
            'SELECT cr.starts_at, cr.timezone, cr.start_time_known FROM competition_round cr WHERE cr.competition_id = :competitionId AND cr.day_known',
            ['competitionId' => $competitionId],
        );

        return $rows;
    }

    /**
     * The publicly visible series' name, null otherwise
     */
    public function seriesName(string $seriesId): null|string
    {
        $visible = IsSeriesPubliclyVisible::SQL_CONDITION;

        $name = $this->database->fetchOne(
            "SELECT cs.name FROM competition_series cs WHERE cs.id = :seriesId AND {$visible}",
            ['seriesId' => $seriesId],
        );

        return is_string($name) ? $name : null;
    }

    /**
     * The competition's rounds that hold the puzzle - revealed only (a round still keeping it secret is left out, as
     * if it held another puzzle), the rounds of $category first, then by start
     *
     * @return list<array{starts_at: string, timezone: null|string, start_time_known: bool, category: string}>
     */
    public function roundsWithPuzzle(string $competitionId, string $puzzleId, string $category, DateTimeImmutable $now): array
    {
        $hidden = RoundPuzzleReveal::sqlHidden('crp', 'cr', ':now');

        /** @var list<array{starts_at: string, timezone: null|string, start_time_known: bool, category: string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cr.starts_at, cr.timezone, cr.start_time_known, CAST(cr.category AS VARCHAR) AS category
FROM competition_round cr
INNER JOIN competition_round_puzzle crp ON crp.round_id = cr.id
INNER JOIN puzzle p ON p.id = crp.puzzle_id
WHERE cr.competition_id = :competitionId
  AND crp.puzzle_id = :puzzleId
  -- A round whose day is not known yet has no day to offer (RoundDay)
  AND cr.day_known
  AND NOT {$hidden}
  AND (p.hide_until IS NULL OR p.hide_until <= CAST(:now AS TIMESTAMP))
ORDER BY CASE WHEN CAST(cr.category AS VARCHAR) = :category THEN 0 ELSE 1 END, cr.starts_at
SQL,
            [
                'competitionId' => $competitionId,
                'puzzleId' => $puzzleId,
                'category' => $category,
                'now' => $now->format('Y-m-d H:i:s'),
            ],
        );

        return $rows;
    }

    /**
     * The day other players' results of the puzzle at the event carry most (a competition: linked to it; a series:
     * every result of the series, its public editions included), with how many carry it and how many there are -
     * finished, not needing verification, a day known exactly, never $playerId's own. Null without such results.
     *
     * @return null|array{day: string, on_day: int, results: int}
     */
    public function mostCommonResultDay(null|string $competitionId, null|string $seriesId, string $puzzleId, null|string $playerId): null|array
    {
        $countsAsSolve = CountsAsSolve::condition('pst');
        $exactDay = DatePrecision::sqlExactDay('pst');
        // A result linked to an edition that is not public (a draft, rejected, unapproved) tells nothing
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $event = $seriesId !== null
            ? 'COALESCE(c.series_id, pst.competition_series_id) = :seriesId'
            : 'pst.competition_id = :competitionId';

        /** @var false|array{day: null|string, on_day: null|int, results: null|int} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
WITH days AS (
    SELECT CAST(COALESCE(pst.finished_at, pst.tracked_at) AS DATE) AS day, COUNT(*) AS on_day
    FROM puzzle_solving_time pst
    LEFT JOIN competition c ON c.id = pst.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    WHERE pst.puzzle_id = :puzzleId
      AND {$event}
      AND (pst.competition_id IS NULL OR {$visible})
      AND pst.suspicious = false
      AND {$countsAsSolve}
      AND {$exactDay}
      AND pst.player_id IS DISTINCT FROM CAST(:playerId AS UUID)
    GROUP BY 1
)
SELECT
    (SELECT CAST(d.day AS VARCHAR) FROM days d ORDER BY d.on_day DESC, d.day LIMIT 1) AS day,
    (SELECT MAX(d.on_day) FROM days d) AS on_day,
    (SELECT SUM(d.on_day) FROM days d) AS results
SQL,
            [
                'puzzleId' => $puzzleId,
                'competitionId' => $competitionId,
                'seriesId' => $seriesId,
                'playerId' => $playerId,
            ],
        );

        if ($row === false || $row['day'] === null) {
            return null;
        }

        return ['day' => $row['day'], 'on_day' => (int) $row['on_day'], 'results' => (int) $row['results']];
    }
}
