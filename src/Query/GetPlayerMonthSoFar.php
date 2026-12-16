<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PlayerMonthSoFar;

/**
 * The month of a player: solves, pieces and the newest puzzle pictures, for the player's own eyes
 * (docs/features/result-page.md "This month"). What counts is Puzzled's rule (YearRecapPersonResults): own results and
 * every pair or team they were in, never a suspicious time or a secret puzzle; an unfinished result adds its pieces but
 * is no solve. A puzzle's held back picture is left out.
 */
readonly final class GetPlayerMonthSoFar
{
    public const int PICTURES = 5;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(string $playerId, DateTimeImmutable $month): PlayerMonthSoFar
    {
        $from = $month->modify('first day of this month')->setTime(0, 0);
        $personResults = YearRecapPersonResults::sqlOfPlayer();
        $pictures = self::PICTURES;

        /** @var array{solves: int, pieces: int|string, pictures: string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
WITH month_results AS (
    SELECT * FROM ({$personResults}) AS person_result
    -- A result known only to its year is in no month
    WHERE person_result.finished_at_precision IS DISTINCT FROM 'year'
)
SELECT
    (SELECT COUNT(*) FROM month_results WHERE is_solve) AS solves,
    (SELECT COALESCE(SUM(pieces_puzzled), 0) FROM month_results) AS pieces,
    (
        SELECT COALESCE(json_agg(json_build_object('image', newest.image, 'time_id', newest.time_id) ORDER BY newest.solved_on, newest.tracked_at), '[]')
        FROM (
            SELECT puzzle.image, month_results.time_id, month_results.solved_on, month_results.tracked_at
            FROM month_results
            INNER JOIN puzzle ON puzzle.id = month_results.puzzle_id
            WHERE month_results.is_solve
                AND puzzle.image IS NOT NULL
                AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= :now)
            ORDER BY month_results.solved_on DESC, month_results.tracked_at DESC
            LIMIT {$pictures}
        ) AS newest
    ) AS pictures
SQL, [
            'playerId' => $playerId,
            'yearStart' => $from->format('Y-m-d H:i:s'),
            'yearEnd' => $from->modify('+1 month')->format('Y-m-d H:i:s'),
            'now' => $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);

        /** @var list<array{image: string, time_id: string}> $newest */
        $newest = json_decode($row['pictures'], true, 512, JSON_THROW_ON_ERROR);

        return new PlayerMonthSoFar($from, (int) $row['solves'], (int) $row['pieces'], array_column($newest, 'image'), $newest === [] ? null : $newest[count($newest) - 1]['time_id']);
    }
}
