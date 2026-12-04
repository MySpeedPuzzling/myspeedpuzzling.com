<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The "usual time" of puzzles for the league's vs-expected award (plan Q1): the puzzle's median time of the league's
 * category from players' own results (`puzzle_statistics`, which already leaves out times needing verification -
 * PuzzleStatisticsCalculator), only when at least MIN_SOLVES times back it. Read only when an award asks for it.
 */
readonly final class GetLeaguePuzzleExpectations
{
    public const int MIN_SOLVES = 10;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return array<string, int> puzzle id (lower case) => seconds
     */
    public function forPuzzles(array $puzzleIds, RoundCategory $category): array
    {
        $puzzleIds = array_values(array_unique(array_filter(array_map(strtolower(...), $puzzleIds), Uuid::isValid(...))));

        if ($puzzleIds === []) {
            return [];
        }

        $suffix = $category->value;

        /** @var list<array{puzzle_id: string, seconds: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT ps.puzzle_id, ps.median_time_{$suffix} AS seconds
FROM puzzle_statistics ps
WHERE ps.puzzle_id IN (:puzzleIds)
    AND ps.median_time_{$suffix} IS NOT NULL
    AND ps.solved_times_{$suffix}_count >= :minSolves
SQL, [
            'puzzleIds' => $puzzleIds,
            'minSolves' => self::MIN_SOLVES,
        ], [
            'puzzleIds' => ArrayParameterType::STRING,
        ]);

        $expected = [];

        foreach ($rows as $row) {
            $expected[strtolower($row['puzzle_id'])] = (int) $row['seconds'];
        }

        return $expected;
    }
}
