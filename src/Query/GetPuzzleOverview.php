<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\TagNotFound;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\PuzzleArtists;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

readonly final class GetPuzzleOverview
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleNotFound
     */
    public function byId(string $puzzleId): PuzzleOverview
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        // The artists in the same statement (the puzzle page's statement budget, PuzzleDetailQueryBudgetTest) - masked
        // for a secret puzzle by PuzzleOverview::fromDatabaseRow()
        $artists = PuzzleArtists::sql('puzzle.id', withSlugs: true);

        $query = <<<SQL
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.hide_image_until,
    puzzle.hide_until,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.name_language,
    {$artists} AS artists,
    puzzle.pieces_count,
    puzzle.is_available,
    puzzle.approved AS puzzle_approved,
    manufacturer.id AS manufacturer_id,
    manufacturer.name AS manufacturer_name,
    manufacturer.slug AS manufacturer_slug,
    ean AS puzzle_ean,
    puzzle.identification_number AS puzzle_identification_number,
    puzzle.ean_absent_confirmed_at IS NOT NULL AS puzzle_ean_absent,
    COALESCE(puzzle_statistics.solved_times_count, 0) AS solved_times,
    puzzle_statistics.average_time_solo,
    puzzle_statistics.fastest_time_solo,
    NULLIF(puzzle_statistics.median_time_solo, puzzle_statistics.fastest_time_solo) AS usual_time_solo,
    puzzle_statistics.average_time_duo,
    puzzle_statistics.fastest_time_duo,
    puzzle_statistics.average_time_team,
    puzzle_statistics.fastest_time_team
FROM puzzle
LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
INNER JOIN manufacturer ON puzzle.manufacturer_id = manufacturer.id
WHERE puzzle.id = :puzzleId
SQL;

        /**
         * @var false|array{
         *     puzzle_id: string,
         *     puzzle_name: string,
         *     puzzle_image: null|string,
         *     puzzle_image_ratio: null|string,
         *     puzzle_alternative_names: string,
         *     name_language: null|string,
         *     puzzle_approved: bool,
         *     manufacturer_id: string,
         *     manufacturer_name: string,
         *     manufacturer_slug: null|string,
         *     pieces_count: int,
         *     average_time_solo: null|string,
         *     fastest_time_solo: null|int,
         *     usual_time_solo: null|int,
         *     average_time_duo: null|string,
         *     fastest_time_duo: null|int,
         *     average_time_team: null|string,
         *     fastest_time_team: null|int,
         *     solved_times: int,
         *     is_available: bool,
         *     puzzle_ean: null|string,
         *     puzzle_identification_number: null|string,
         *     hide_image_until: null|string,
         *     hide_until: null|string,
         *     puzzle_ean_absent: bool,
         *     artists: string,
         * } $row
         */
        $row = $this->database
            ->executeQuery($query, [
                'puzzleId' => $puzzleId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAssociative();

        if (is_array($row) === false) {
            throw new PuzzleNotFound();
        }

        return PuzzleOverview::fromDatabaseRow($row, $this->clock->now());
    }

    /**
     * Every listed puzzle in one statement, keyed by id; ids the catalogue does
     * not know are simply absent. Same shape and image masking as byId().
     *
     * @param list<string> $puzzleIds
     * @return array<string, PuzzleOverview>
     */
    public function byIds(array $puzzleIds): array
    {
        $puzzleIds = array_values(array_unique(array_filter($puzzleIds, Uuid::isValid(...))));

        if ($puzzleIds === []) {
            return [];
        }

        $query = <<<SQL
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.hide_image_until,
    puzzle.hide_until,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.pieces_count,
    puzzle.is_available,
    puzzle.approved AS puzzle_approved,
    manufacturer.id AS manufacturer_id,
    manufacturer.name AS manufacturer_name,
    manufacturer.slug AS manufacturer_slug,
    ean AS puzzle_ean,
    puzzle.identification_number AS puzzle_identification_number,
    COALESCE(puzzle_statistics.solved_times_count, 0) AS solved_times,
    puzzle_statistics.average_time_solo,
    puzzle_statistics.fastest_time_solo,
    NULLIF(puzzle_statistics.median_time_solo, puzzle_statistics.fastest_time_solo) AS usual_time_solo,
    puzzle_statistics.average_time_duo,
    puzzle_statistics.fastest_time_duo,
    puzzle_statistics.average_time_team,
    puzzle_statistics.fastest_time_team
FROM puzzle
LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
INNER JOIN manufacturer ON puzzle.manufacturer_id = manufacturer.id
WHERE puzzle.id IN (:puzzleIds)
SQL;

        $rows = $this->database
            ->executeQuery($query, [
                'puzzleIds' => $puzzleIds,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ], [
                'puzzleIds' => ArrayParameterType::STRING,
            ])
            ->fetchAllAssociative();

        $result = [];

        $now = $this->clock->now();

        foreach ($rows as $row) {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     puzzle_alternative_names: string,
             *     puzzle_approved: bool,
             *     manufacturer_id: string,
             *     manufacturer_name: string,
             *     manufacturer_slug: null|string,
             *     pieces_count: int,
             *     average_time_solo: null|string,
             *     fastest_time_solo: null|int,
             *     usual_time_solo: null|int,
             *     average_time_duo: null|string,
             *     fastest_time_duo: null|int,
             *     average_time_team: null|string,
             *     fastest_time_team: null|int,
             *     solved_times: int,
             *     is_available: bool,
             *     puzzle_ean: null|string,
             *     puzzle_identification_number: null|string,
             *     hide_image_until: null|string,
             *     hide_until: null|string,
             * } $row
             */
            $result[$row['puzzle_id']] = PuzzleOverview::fromDatabaseRow($row, $now);
        }

        return $result;
    }

    /**
     * @return array<PuzzleOverview>
     * @throws TagNotFound
     */
    public function byTagId(string $tagId): array
    {
        if (Uuid::isValid($tagId) === false) {
            throw new TagNotFound();
        }

        // The event's tag lists the puzzle - its rounds' reveal rules still apply (RoundPuzzleReveal), like on the
        // event's round list: hidden entirely until the reveal, or without its picture - also while an unboxed round
        // keeps it back until its results are first published (RoundPuzzleReveal::sqlImageHidden())
        $roundHidden = RoundPuzzleReveal::sqlHidden('crp', 'cr');
        $roundImageHidden = RoundPuzzleReveal::sqlImageHidden('crp', 'cr');
        $roundHidesPicture = "EXISTS (SELECT 1 FROM competition_round_puzzle crp INNER JOIN competition_round cr ON cr.id = crp.round_id WHERE crp.puzzle_id = puzzle.id AND {$roundImageHidden})";
        $roundHidesPuzzle = "EXISTS (SELECT 1 FROM competition_round_puzzle crp INNER JOIN competition_round cr ON cr.id = crp.round_id WHERE crp.puzzle_id = puzzle.id AND {$roundHidden} AND COALESCE(crp.hide_mode, 'entirely') = 'entirely')";

        $query = <<<SQL
WITH tagged_puzzles AS (
    SELECT puzzle_id
    FROM tag_puzzle
    WHERE tag_id = :tagId
)
SELECT
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    CASE WHEN (puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp) OR {$roundHidesPicture} THEN NULL ELSE puzzle.image END AS puzzle_image,
    CASE WHEN (puzzle.hide_image_until IS NOT NULL AND puzzle.hide_image_until > :now::timestamp) OR {$roundHidesPicture} THEN NULL ELSE puzzle.image_ratio END AS puzzle_image_ratio,
    puzzle.hide_image_until,
    puzzle.alternative_names AS puzzle_alternative_names,
    puzzle.pieces_count,
    puzzle.is_available,
    puzzle.approved AS puzzle_approved,
    manufacturer.id AS manufacturer_id,
    manufacturer.name AS manufacturer_name,
    manufacturer.slug AS manufacturer_slug,
    ean AS puzzle_ean,
    puzzle.identification_number AS puzzle_identification_number,
    COALESCE(puzzle_statistics.solved_times_count, 0) AS solved_times,
    puzzle_statistics.average_time_solo,
    puzzle_statistics.fastest_time_solo,
    NULLIF(puzzle_statistics.median_time_solo, puzzle_statistics.fastest_time_solo) AS usual_time_solo,
    puzzle_statistics.average_time_duo,
    puzzle_statistics.fastest_time_duo,
    puzzle_statistics.average_time_team,
    puzzle_statistics.fastest_time_team
FROM puzzle
LEFT JOIN puzzle_statistics ON puzzle_statistics.puzzle_id = puzzle.id
INNER JOIN manufacturer ON puzzle.manufacturer_id = manufacturer.id
INNER JOIN tagged_puzzles ON tagged_puzzles.puzzle_id = puzzle.id
WHERE (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    AND NOT {$roundHidesPuzzle}
ORDER BY solved_times DESC
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'tagId' => $tagId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        $now = $this->clock->now();

        return array_map(static function (array $row) use ($now): PuzzleOverview {
            /**
             * @var array{
             *     puzzle_id: string,
             *     puzzle_name: string,
             *     puzzle_image: null|string,
             *     puzzle_image_ratio: null|string,
             *     puzzle_alternative_names: string,
             *     puzzle_approved: bool,
             *     manufacturer_name: string,
             *     manufacturer_id: string,
             *     manufacturer_slug: null|string,
             *     pieces_count: int,
             *     average_time_solo: null|string,
             *     fastest_time_solo: null|int,
             *     usual_time_solo: null|int,
             *     average_time_duo: null|string,
             *     fastest_time_duo: null|int,
             *     average_time_team: null|string,
             *     fastest_time_team: null|int,
             *     solved_times: int,
             *     is_available: bool,
             *     puzzle_ean: null|string,
             *     puzzle_identification_number: null|string,
             *     hide_image_until: null|string,
             * } $row
             */

            return PuzzleOverview::fromDatabaseRow($row, $now);
        }, $data);
    }
}
