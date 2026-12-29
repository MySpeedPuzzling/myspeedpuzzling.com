<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\SharedCollectionOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Results\AddableSharedCollection;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\CollectionLevel;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\OpenCollectionItem;

/**
 * "Shared with you" on the viewer's own library: the collections other players shared with them that they may open
 * right now - CollectionAccess's rule (still shared, no block either way, a private owner only when the viewer is on
 * the profile's allow list, so the owner is never masked here). One statement, an index lookup on
 * `collection_viewer.viewer_id` that finds nothing for nearly everybody; the counts run only for the rows found.
 */
readonly final class GetCollectionsSharedWithViewer
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    /**
     * @return list<SharedCollectionOverview> newest share first
     */
    public function forViewer(string $viewerId): array
    {
        if (Uuid::isValid($viewerId) === false) {
            return [];
        }

        $counts = CollectionAccess::sqlViewerRowCounts('cv', ':viewerId');
        // An organization's collection while the organization is publicly visible, under its name - never its holder's
        // (organization-collections.md O12, O13)
        $organizationShown = '(c.organization_id IS NULL OR ' . IsOrganizationPubliclyVisible::SQL_CONDITION . ')';

        $level = CollectionAccess::sqlLevel('cv');

        // What the collection's page lists for them - a number with the finished ones would give those away
        $open = OpenCollectionItem::joinedCondition('ci', 'c');
        $shown = $this->secretPuzzlesOnLists->sqlInCollections('ci');

        $query = <<<SQL
SELECT
    cv.owner_id,
    owner.code AS owner_code,
    owner.name AS owner_name,
    owner.country AS owner_country,
    owner.avatar AS owner_avatar,
    o.name AS organization_name,
    cv.collection_id,
    {$level} AS level,
    c.name AS collection_name,
    c.type AS collection_type,
    CASE WHEN cv.collection_id IS NULL THEN owner.collection_icon ELSE c.icon END AS collection_icon,
    CASE WHEN cv.collection_id IS NULL THEN owner.collection_color ELSE c.color END AS collection_color,
    CASE
        WHEN cv.collection_id IS NULL THEN (
            SELECT COUNT(*) FROM collection_item ci
            WHERE ci.player_id = cv.owner_id AND ci.collection_id IS NULL{$shown}
        )
        ELSE (
            SELECT COUNT(*) FROM collection_item ci
            WHERE ci.collection_id = cv.collection_id AND {$open}{$shown}
        )
    END AS item_count
FROM collection_viewer cv
INNER JOIN player owner ON owner.id = cv.owner_id
LEFT JOIN collection c ON c.id = cv.collection_id
LEFT JOIN organization o ON o.id = c.organization_id
WHERE cv.viewer_id = :viewerId
    AND {$counts}
    AND {$organizationShown}
ORDER BY cv.added_at DESC, cv.id
SQL;

        $rows = $this->database->executeQuery($query, $this->parameters($viewerId))->fetchAllAssociative();

        return array_map(static function (array $row): SharedCollectionOverview {
            /**
             * @var array{
             *     owner_id: string,
             *     owner_code: string,
             *     owner_name: null|string,
             *     owner_country: null|string,
             *     owner_avatar: null|string,
             *     organization_name: null|string,
             *     collection_id: null|string,
             *     level: string,
             *     collection_name: null|string,
             *     collection_type: null|string,
             *     collection_icon: null|string,
             *     collection_color: null|string,
             *     item_count: int|string,
             * } $row
             */

            return new SharedCollectionOverview(
                ownerId: $row['owner_id'],
                ownerCode: $row['owner_code'],
                ownerName: $row['owner_name'],
                ownerCountry: CountryCode::fromCode($row['owner_country']),
                ownerAvatar: $row['owner_avatar'],
                collectionId: $row['collection_id'],
                collectionName: $row['collection_name'],
                itemCount: (int) $row['item_count'],
                look: CollectionLook::fromStored($row['collection_type'], $row['collection_icon'], $row['collection_color']),
                level: CollectionLevel::from($row['level']),
                organizationName: $row['organization_name'],
            );
        }, $rows);
    }

    /**
     * The collections of others the viewer may add a puzzle to, for its "Add to collection" window - with whether it is
     * on the list, as the viewer sees it. The owner's finished ones say "not on it" like everywhere (OpenCollectionItem).
     *
     * @return list<AddableSharedCollection> by name
     */
    public function addableFor(string $viewerId, string $puzzleId): array
    {
        if (Uuid::isValid($viewerId) === false || Uuid::isValid($puzzleId) === false) {
            return [];
        }

        $counts = CollectionAccess::sqlViewerRowCounts('cv', ':viewerId');
        // An organization's collection while the organization is publicly visible, under its name - never its holder's
        // (organization-collections.md O12, O13)
        $organizationShown = '(c.organization_id IS NULL OR ' . IsOrganizationPubliclyVisible::SQL_CONDITION . ')';
        $level = CollectionAccess::sqlLevel('cv');
        $open = OpenCollectionItem::joinedCondition('ci', 'c');

        /** @var list<array{collection_id: string, collection_name: string, owner_name: null|string, owner_code: string, organization_name: null|string, type: string, icon: null|string, color: null|string, has_puzzle: bool, added_by_viewer: bool}> $rows */
        $rows = $this->database
            ->executeQuery(
                <<<SQL
SELECT
    c.id AS collection_id,
    c.name AS collection_name,
    owner.name AS owner_name,
    owner.code AS owner_code,
    o.name AS organization_name,
    c.type,
    c.icon,
    c.color,
    ci.id IS NOT NULL AS has_puzzle,
    COALESCE(ci.added_by_id = cv.viewer_id, false) AS added_by_viewer
FROM collection_viewer cv
INNER JOIN collection c ON c.id = cv.collection_id
INNER JOIN player owner ON owner.id = cv.owner_id
LEFT JOIN organization o ON o.id = c.organization_id
LEFT JOIN collection_item ci ON ci.collection_id = c.id AND ci.puzzle_id = :puzzleId AND {$open}
WHERE cv.viewer_id = :viewerId
    AND cv.level <> 'see'
    AND {$level} <> 'see'
    AND {$counts}
    AND {$organizationShown}
ORDER BY LOWER(c.name), c.id
SQL,
                [...$this->parameters($viewerId), 'puzzleId' => $puzzleId],
            )
            ->fetchAllAssociative();

        return array_map(static fn (array $row): AddableSharedCollection => new AddableSharedCollection(
            collectionId: $row['collection_id'],
            collectionName: $row['collection_name'],
            ownerName: $row['owner_name'],
            ownerCode: $row['owner_code'],
            look: CollectionLook::fromStored($row['type'], $row['icon'], $row['color']),
            hasPuzzle: $row['has_puzzle'],
            addedByViewer: $row['added_by_viewer'],
            organizationName: $row['organization_name'],
        ), $rows);
    }

    /**
     * @return array{viewerId: string, now: string}
     */
    private function parameters(string $viewerId): array
    {
        return ['viewerId' => strtolower($viewerId), 'now' => $this->clock->now()->format('Y-m-d H:i:s')];
    }
}
