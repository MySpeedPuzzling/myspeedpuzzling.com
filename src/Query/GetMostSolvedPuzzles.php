<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\MostSolvedPuzzle;

readonly final class GetMostSolvedPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<MostSolvedPuzzle>
     */
    public function top(int $howManyPuzzles): array
    {
        $query = <<<SQL
SELECT
    puzzle.id AS puzzle_id,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.name AS puzzle_name,
    puzzle_statistics.solved_times_count AS solved_times,
    puzzle_statistics.average_time_solo,
    puzzle_statistics.fastest_time_solo,
    puzzle.pieces_count,
    manufacturer.name AS manufacturer_name
FROM puzzle_statistics
INNER JOIN puzzle ON puzzle.id = puzzle_statistics.puzzle_id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE puzzle_statistics.solved_times_count > 0
ORDER BY solved_times DESC
LIMIT :howManyPuzzles
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'howManyPuzzles' => $howManyPuzzles,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): MostSolvedPuzzle {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     solved_times: int,
             *     pieces_count: int,
             *     average_time_solo: string,
             *     fastest_time_solo: int,
             *     manufacturer_name: string,
             * } $row
             */

            return MostSolvedPuzzle::fromDatabaseRow($row);
        }, $data);
    }

    /**
     * @return array<MostSolvedPuzzle>
     */
    public function topInMonth(int $limit, int $month, int $year): array
    {
        $startDate = sprintf('%04d-%02d-01', $year, $month);
        $endDate = $month === 12
            ? sprintf('%04d-01-01', $year + 1)
            : sprintf('%04d-%02d-01', $year, $month + 1);

        // An unfinished result is not a solve (CountsAsSolve)
        $countsAsSolve = CountsAsSolve::condition('pst');

        // Counted per puzzle first, the puzzle and its brand joined for the top rows only: joining first hashed every
        // puzzle and brand before aggregating (production 2026-12-05, the full month of November: 63 -> 31 ms; the
        // statement grows with the month's results, so it is slowest at the end of a month). Equal counts in puzzle id
        // order, so the list does not reshuffle between renders.
        $query = <<<SQL
WITH counted AS MATERIALIZED (
    SELECT
        pst.puzzle_id,
        COUNT(*) AS solved_times,
        AVG(CASE WHEN pst.team IS NULL THEN pst.seconds_to_solve END) AS average_time_solo,
        MIN(CASE WHEN pst.team IS NULL THEN pst.seconds_to_solve END) AS fastest_time_solo
    FROM puzzle_solving_time pst
    WHERE pst.tracked_at >= :startDate
      AND pst.tracked_at < :endDate
      AND pst.suspicious = false
      AND {$countsAsSolve}
    GROUP BY pst.puzzle_id
)
SELECT
    puzzle.id AS puzzle_id,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.name AS puzzle_name,
    counted.solved_times,
    counted.average_time_solo,
    counted.fastest_time_solo,
    puzzle.pieces_count,
    manufacturer.name AS manufacturer_name
FROM (SELECT * FROM counted ORDER BY counted.solved_times DESC, counted.puzzle_id) counted
INNER JOIN puzzle ON puzzle.id = counted.puzzle_id
INNER JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
ORDER BY counted.solved_times DESC, counted.puzzle_id
LIMIT :howManyPuzzles
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'howManyPuzzles' => $limit,
                'startDate' => $startDate,
                'endDate' => $endDate,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): MostSolvedPuzzle {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     solved_times: int,
             *     pieces_count: int,
             *     average_time_solo: null|string,
             *     fastest_time_solo: null|int,
             *     manufacturer_name: string,
             * } $row
             */

            return MostSolvedPuzzle::fromDatabaseRow($row);
        }, $data);
    }
}
