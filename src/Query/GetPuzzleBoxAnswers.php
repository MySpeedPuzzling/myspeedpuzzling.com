<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;

/**
 * What moderators answered about groups of puzzles already: in one box, or in separate ones.
 */
readonly final class GetPuzzleBoxAnswers
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The name of a box all of these puzzles are in.
     *
     * @param list<string> $puzzleIds Each once
     */
    public function boxOfAll(array $puzzleIds): null|string
    {
        $name = $this->database->fetchOne(<<<SQL
SELECT box.name
FROM puzzle_box_item item
JOIN puzzle_box box ON box.id = item.puzzle_box_id
WHERE item.puzzle_id IN (:puzzleIds)
GROUP BY box.id
HAVING count(*) = :count
ORDER BY box.confirmed_at
LIMIT 1
SQL, ['puzzleIds' => $puzzleIds, 'count' => count($puzzleIds)], ['puzzleIds' => ArrayParameterType::STRING]);

        return is_string($name) ? $name : null;
    }

    /**
     * @param list<string> $puzzleIds Each once
     */
    public function areSeparate(array $puzzleIds): bool
    {
        return $this->database->fetchOne(<<<SQL
SELECT 1
FROM puzzle_box_separation_item item
WHERE item.puzzle_id IN (:puzzleIds)
GROUP BY item.separation_id
HAVING count(*) = :count
LIMIT 1
SQL, ['puzzleIds' => $puzzleIds, 'count' => count($puzzleIds)], ['puzzleIds' => ArrayParameterType::STRING]) !== false;
    }

    /**
     * The puzzles of every card a moderator answered - the nightly job never asks about them again, also when some were
     * left out of the box.
     *
     * @return list<list<string>>
     */
    public function answeredGroups(): array
    {
        /** @var list<string> $groups */
        $groups = $this->database->fetchFirstColumn(
            'SELECT puzzle_ids FROM puzzle_box_suggestion WHERE status NOT IN (:open)',
            ['open' => [PuzzleBoxSuggestionStatus::Pending->value, PuzzleBoxSuggestionStatus::Outdated->value]],
            ['open' => ArrayParameterType::STRING],
        );

        return array_map(static function (string $group): array {
            /** @var list<string> $puzzleIds */
            $puzzleIds = json_decode($group, true, flags: JSON_THROW_ON_ERROR);

            return $puzzleIds;
        }, $groups);
    }
}
