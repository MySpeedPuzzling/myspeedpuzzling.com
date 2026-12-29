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
     * On a card a moderator answered with a box or with separate boxes - also when some were left out of the box.
     *
     * @param list<string> $puzzleIds Lower case
     */
    public function areOnAnAnsweredCard(array $puzzleIds): bool
    {
        return $this->database->fetchOne(
            'SELECT 1 FROM puzzle_box_suggestion WHERE status IN (:answers) AND puzzle_ids @> :puzzleIds::jsonb LIMIT 1',
            [
                'answers' => [PuzzleBoxSuggestionStatus::OneBox->value, PuzzleBoxSuggestionStatus::SeparateBoxes->value],
                'puzzleIds' => json_encode($puzzleIds, JSON_THROW_ON_ERROR),
            ],
            ['answers' => ArrayParameterType::STRING],
        ) !== false;
    }

    /**
     * Everybody who suggested a box a moderator confirmed, with any of these puzzles in it.
     *
     * @param list<string> $puzzleIds
     * @return list<string>
     */
    public function suggestersOf(array $puzzleIds): array
    {
        /** @var list<string> $playerIds */
        $playerIds = $this->database->fetchFirstColumn(<<<SQL
SELECT DISTINCT voice.player_id
FROM puzzle_box_suggestion suggestion
CROSS JOIN LATERAL jsonb_array_elements_text(suggestion.puzzle_ids) suggested(puzzle_id)
JOIN puzzle_box_suggestion_voice voice ON voice.suggestion_id = suggestion.id
WHERE suggestion.status = :oneBox
    AND suggested.puzzle_id IN (:puzzleIds)
    AND voice.player_id IS NOT NULL
SQL, ['oneBox' => PuzzleBoxSuggestionStatus::OneBox->value, 'puzzleIds' => $puzzleIds], ['puzzleIds' => ArrayParameterType::STRING]);

        return $playerIds;
    }

    /**
     * The box a card about these puzzles adds to.
     *
     * @param list<string> $puzzleIds
     */
    public function boxWithMostOf(array $puzzleIds): null|string
    {
        $boxId = $this->database->fetchOne(
            'SELECT puzzle_box_id FROM puzzle_box_item WHERE puzzle_id IN (:puzzleIds) GROUP BY puzzle_box_id ORDER BY count(*) DESC, puzzle_box_id LIMIT 1',
            ['puzzleIds' => $puzzleIds],
            ['puzzleIds' => ArrayParameterType::STRING],
        );

        return is_string($boxId) ? $boxId : null;
    }

    /**
     * @return list<string>
     */
    public function puzzleIdsIn(string $boxId): array
    {
        /** @var list<string> $puzzleIds */
        $puzzleIds = $this->database->fetchFirstColumn('SELECT puzzle_id FROM puzzle_box_item WHERE puzzle_box_id = :id', ['id' => $boxId]);

        return $puzzleIds;
    }

    /**
     * SQL that is true when a moderator told two puzzles apart. The arguments are ours, never input.
     */
    public static function sqlToldApart(string $puzzleA, string $puzzleB): string
    {
        return <<<SQL
(EXISTS (
    SELECT 1 FROM puzzle_box_item box_a JOIN puzzle_box_item box_b ON box_b.puzzle_box_id = box_a.puzzle_box_id
    WHERE box_a.puzzle_id = {$puzzleA} AND box_b.puzzle_id = {$puzzleB}
) OR EXISTS (
    SELECT 1 FROM puzzle_box_separation_item apart_a JOIN puzzle_box_separation_item apart_b ON apart_b.separation_id = apart_a.separation_id
    WHERE apart_a.puzzle_id = {$puzzleA} AND apart_b.puzzle_id = {$puzzleB}
))
SQL;
    }

    /**
     * Boxes a barcode belongs to, by the barcode - printed on the box, or on its puzzles.
     *
     * @param list<string> $eans
     * @return array<string, array{boxId: string, name: string}>
     */
    public function boxesWithBarcodes(array $eans): array
    {
        $boxes = [];

        foreach ($eans as $ean) {
            $row = $this->database->fetchAssociative(<<<SQL
SELECT box.id, box.name
FROM puzzle_box box
WHERE :ean = ANY(string_to_array(replace(COALESCE(box.ean, ''), ' ', ''), ','))
    OR EXISTS (
        SELECT 1 FROM puzzle_box_item item JOIN puzzle ON puzzle.id = item.puzzle_id
        WHERE item.puzzle_box_id = box.id AND :ean = ANY(string_to_array(replace(COALESCE(puzzle.ean, ''), ' ', ''), ','))
    )
ORDER BY box.confirmed_at
LIMIT 1
SQL, ['ean' => $ean]);

            if ($row !== false && is_string($row['id']) && is_string($row['name'])) {
                $boxes[$ean] = ['boxId' => $row['id'], 'name' => $row['name']];
            }
        }

        return $boxes;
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
