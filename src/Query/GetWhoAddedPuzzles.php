<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\WhoAddedPuzzle;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * "Added by …" on the puzzles of a shared collection (docs/features/collections/types-and-look.md "Adding together").
 * Only for a viewer CollectionAccess::seesWhoAdded() lets - the caller asks it, and only when a puzzle of the list was
 * added by somebody else (CollectionItemOverview::$addedBySomeoneElse). Blocked either way or private to the viewer = masked.
 */
readonly final class GetWhoAddedPuzzles
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * @return array<string, WhoAddedPuzzle> keyed by the item's id
     */
    public function inCollection(string $collectionId, null|string $viewerId): array
    {
        return $this->where('ci.collection_id = :id', $collectionId, $viewerId);
    }

    /**
     * Every collection of the owner - their export.
     *
     * @return array<string, WhoAddedPuzzle> keyed by the item's id
     */
    public function inCollectionsOf(string $ownerId): array
    {
        return $this->where('ci.player_id = :id', $ownerId, $ownerId);
    }

    /**
     * One item of the signed-in owner.
     */
    public function ofOwnItem(string $itemId, string $ownerId): null|WhoAddedPuzzle
    {
        return $this->where('ci.id = :id AND ci.player_id = ' . EventCollectionSql::viewer($ownerId), $itemId, $ownerId)[$itemId] ?? null;
    }

    /**
     * @return array<string, WhoAddedPuzzle>
     */
    private function where(string $condition, string $id, null|string $viewerId): array
    {
        $viewer = EventCollectionSql::viewer($viewerId);
        $blocked = EventCollectionSql::isBlocked($viewer, 'pl.id');
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('pl');

        /** @var list<array{item_id: string, is_viewer: bool, is_former: bool, player_id: null|string, player_name: null|string, player_code: null|string}> $rows */
        $rows = $this->database
            ->executeQuery(
                <<<SQL
WITH added AS MATERIALIZED (
    SELECT ci.id, ci.added_by_id FROM collection_item ci WHERE {$condition} AND ci.added_by_someone_else
),
adder AS MATERIALIZED (
    SELECT pl.id, pl.name, pl.code,
        COALESCE(pl.id = {$viewer}, false) AS is_viewer,
        (COALESCE(pl.id <> {$viewer}, true) AND ({$blocked} OR {$isPrivate})) AS is_masked
    FROM player pl
    WHERE pl.id IN (SELECT added.added_by_id FROM added)
)
SELECT
    added.id AS item_id,
    COALESCE(adder.is_viewer, false) AS is_viewer,
    added.added_by_id IS NULL AS is_former,
    CASE WHEN adder.is_masked THEN NULL ELSE adder.id END AS player_id,
    CASE WHEN adder.is_masked THEN NULL ELSE adder.name END AS player_name,
    CASE WHEN adder.is_masked THEN NULL ELSE adder.code END AS player_code
FROM added
LEFT JOIN adder ON adder.id = added.added_by_id
SQL,
                ['id' => $id],
            )
            ->fetchAllAssociative();

        $whoAdded = [];

        foreach ($rows as $row) {
            $whoAdded[$row['item_id']] = new WhoAddedPuzzle(
                isViewer: $row['is_viewer'],
                isFormer: $row['is_former'],
                playerId: $row['player_id'],
                playerName: $row['player_name'],
                playerCode: $row['player_code'],
            );
        }

        return $whoAdded;
    }
}
