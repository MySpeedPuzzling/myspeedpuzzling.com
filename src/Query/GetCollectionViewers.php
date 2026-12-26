<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CollectionViewerOverview;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;

/**
 * The people a collection is shared with, as its OWNER manages them ("Who can see this collection",
 * docs/features/collections/home-collection/sharing.md). What a viewer is shown is never decided here but in
 * CollectionAccess. `null` collection = the owner's main collection.
 */
readonly final class GetCollectionViewers
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * Newest first. `seesProfile` = the owner's profile is public, or the viewer is on its allow list - a chosen
     * viewer of a private profile opens the collection only then (the page says so). An admin-imposed block is
     * invisible to the owner everywhere else, so it does not thin out this list either. A viewer who is private to the
     * owner (chosen by their code) is a masked row: no name, country or picture (PrivateProfileAccess).
     *
     * @return list<CollectionViewerOverview>
     */
    public function of(string $ownerId, null|string $collectionId): array
    {
        if (Uuid::isValid($ownerId) === false || ($collectionId !== null && Uuid::isValid($collectionId) === false)) {
            return [];
        }

        $collectionCondition = $collectionId === null
            ? 'collection_viewer.collection_id IS NULL'
            : 'collection_viewer.collection_id = :collectionId';

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('viewer');

        $query = <<<SQL
SELECT
    viewer.id AS player_id,
    viewer.code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE viewer.name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE viewer.country END AS player_country,
    CASE WHEN {$isPrivate} THEN NULL ELSE viewer.avatar END AS player_avatar,
    {$isPrivate} AS is_private,
    collection_viewer.level,
    collection_viewer.added_at,
    (
        owner.is_private = false
        OR EXISTS (
            SELECT 1 FROM private_profile_viewer
            WHERE private_profile_viewer.owner_id = owner.id AND private_profile_viewer.viewer_id = viewer.id
        )
    ) AS sees_profile
FROM collection_viewer
INNER JOIN player viewer ON viewer.id = collection_viewer.viewer_id
INNER JOIN player owner ON owner.id = collection_viewer.owner_id
WHERE collection_viewer.owner_id = :ownerId
    AND {$collectionCondition}
ORDER BY collection_viewer.added_at DESC, viewer.code
SQL;

        $parameters = ['ownerId' => $ownerId];

        if ($collectionId !== null) {
            $parameters['collectionId'] = $collectionId;
        }

        $rows = $this->database->executeQuery($query, $parameters)->fetchAllAssociative();

        return array_map(static function (array $row): CollectionViewerOverview {
            /**
             * @var array{
             *     player_id: string,
             *     player_code: string,
             *     player_name: null|string,
             *     player_country: null|string,
             *     player_avatar: null|string,
             *     is_private: bool,
             *     level: string,
             *     sees_profile: bool,
             *     added_at: string,
             * } $row
             */

            return CollectionViewerOverview::fromDatabaseRow($row);
        }, $rows);
    }

    public function countOf(string $ownerId, null|string $collectionId): int
    {
        if (Uuid::isValid($ownerId) === false || ($collectionId !== null && Uuid::isValid($collectionId) === false)) {
            return 0;
        }

        if ($collectionId === null) {
            $count = $this->database->executeQuery(
                'SELECT COUNT(*) FROM collection_viewer WHERE owner_id = :ownerId AND collection_id IS NULL',
                ['ownerId' => $ownerId],
            )->fetchOne();
        } else {
            $count = $this->database->executeQuery(
                'SELECT COUNT(*) FROM collection_viewer WHERE owner_id = :ownerId AND collection_id = :collectionId',
                ['ownerId' => $ownerId, 'collectionId' => $collectionId],
            )->fetchOne();
        }

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * How many people each collection of the owner is shared with: collection id (or "main") => count. For the
     * owner's library overview, one statement, only asked when a collection there is shared.
     *
     * @return array<string, int>
     */
    public function countsByCollectionOf(string $ownerId): array
    {
        if (Uuid::isValid($ownerId) === false) {
            return [];
        }

        /** @var list<array{collection_id: null|string, viewers: int}> $rows */
        $rows = $this->database->executeQuery(
            'SELECT collection_id, COUNT(*) AS viewers FROM collection_viewer WHERE owner_id = :ownerId GROUP BY collection_id',
            ['ownerId' => $ownerId],
        )->fetchAllAssociative();

        $counts = [];

        foreach ($rows as $row) {
            $counts[$row['collection_id'] ?? 'main'] = (int) $row['viewers'];
        }

        return $counts;
    }
}
