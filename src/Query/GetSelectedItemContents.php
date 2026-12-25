<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\SelectedItemContents;
use SpeedPuzzling\Web\Value\OwnedCollectionItem;

/**
 * For the question before several ticked puzzles leave (docs/features/undo.md): one statement for any number of them. Asked
 * only about the items the answer deletes - the same rule as RemovePuzzlesFromCollectionHandler and
 * RemovePuzzlesFromAllCollectionsHandler.
 */
readonly final class GetSelectedItemContents
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @param null|string $collectionId null = the main collection
     */
    public function inCollection(string $playerId, null|string $collectionId, array $puzzleIds): SelectedItemContents
    {
        return $collectionId === null
            ? $this->contents('ci.collection_id IS NULL', $playerId, $puzzleIds)
            : $this->contents('ci.collection_id = :collectionId', $playerId, $puzzleIds, ['collectionId' => $collectionId]);
    }

    /**
     * In every collection of puzzles the player has ("Remove from collections" on the Unsolved page).
     *
     * @param list<string> $puzzleIds
     */
    public function inOwnedCollections(string $playerId, array $puzzleIds): SelectedItemContents
    {
        return $this->contents(OwnedCollectionItem::condition('ci'), $playerId, $puzzleIds);
    }

    /**
     * @param list<string> $puzzleIds
     * @param array<string, string> $parameters
     */
    private function contents(string $where, string $playerId, array $puzzleIds, array $parameters = []): SelectedItemContents
    {
        /** @var array{holding: int, comments: null|bool, copies: null|bool, photos: null|bool, own_fields: null|bool} $row */
        $row = $this->database->executeQuery(
            <<<SQL
SELECT
    COUNT(DISTINCT item.puzzle_id) FILTER (WHERE item.has_comment OR item.has_copies OR item.has_photos OR item.has_own_fields) AS holding,
    BOOL_OR(item.has_comment) AS comments,
    BOOL_OR(item.has_copies) AS copies,
    BOOL_OR(item.has_photos) AS photos,
    BOOL_OR(item.has_own_fields) AS own_fields
FROM (
    SELECT
        ci.puzzle_id,
        COALESCE(ci.comment, '') <> '' AS has_comment,
        ci.copies > 1 AS has_copies,
        EXISTS (SELECT 1 FROM copy_photo WHERE copy_photo.collection_item_id = ci.id) AS has_photos,
        ci.custom_values IS NOT NULL AS has_own_fields
    FROM collection_item ci
    WHERE ci.player_id = :playerId AND ci.puzzle_id IN (:puzzleIds) AND {$where}
) item
SQL,
            ['playerId' => $playerId, 'puzzleIds' => $puzzleIds, ...$parameters],
            ['puzzleIds' => ArrayParameterType::STRING],
        )->fetchAssociative();

        return new SelectedItemContents(
            $row['holding'],
            $row['comments'] ?? false,
            $row['copies'] ?? false,
            $row['photos'] ?? false,
            $row['own_fields'] ?? false,
        );
    }
}
