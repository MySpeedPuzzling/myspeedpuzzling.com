<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CollectionOverviewWithCount;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\SecretPuzzlesOnLists;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\OpenCollectionItem;

readonly final class GetPlayerCollectionsWithCounts
{
    public function __construct(
        private Connection $database,
        private CollectionAccess $collectionAccess,
        private SecretPuzzlesOnLists $secretPuzzlesOnLists,
    ) {
    }

    public function countSystemCollection(string $playerId): int
    {
        $shown = $this->secretPuzzlesOnLists->sqlInCollections('collection_item', $playerId);
        $systemCountQuery = <<<SQL
SELECT COUNT(*) as item_count
FROM collection_item
WHERE player_id = :playerId AND collection_id IS NULL{$shown}
SQL;

        $systemCountResult = $this->database
            ->executeQuery($systemCountQuery, [
                'playerId' => $playerId,
            ])
            ->fetchOne();

        return is_numeric($systemCountResult) ? (int) $systemCountResult : 0;
    }

    /**
     * The custom collections the current viewer may see (CollectionAccess): all of them for the owner, public ones
     * for guests and tokens without a player, plus the ones shared with a chosen viewer - in the same statement.
     *
     * @return array<CollectionOverviewWithCount>
     */
    public function byPlayerIdForViewer(string $playerId): array
    {
        $viewerId = $this->collectionAccess->viewerId();

        if ($viewerId === strtolower($playerId)) {
            return $this->byPlayerId($playerId);
        }

        if ($viewerId === null) {
            return $this->byPlayerId($playerId, includePrivate: false);
        }

        $shared = CollectionAccess::sqlSharedCustomCollection('c', ':viewerId');
        $collections = $this->fetch($playerId, "AND c.organization_id IS NULL AND (c.visibility = 'public' OR {$shared})", ['viewerId' => $viewerId]);

        foreach ($collections as $collection) {
            if ($collection->visibility === CollectionVisibility::Shared) {
                $this->collectionAccess->noteSharedCollectionShown();
            }
        }

        return $collections;
    }

    /**
     * `includePrivate: false` = public ones only (a shared collection is not public - fails closed).
     *
     * @return array<CollectionOverviewWithCount>
     */
    public function byPlayerId(string $playerId, bool $includePrivate = true): array
    {
        // An organization's collection is listed only to its holder: anybody else would learn who is on its team
        // (organization-collections.md O13) - it shows on the organization's page
        return $this->fetch($playerId, $includePrivate ? '' : "AND c.visibility = 'public' AND c.organization_id IS NULL", []);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<CollectionOverviewWithCount>
     */
    private function fetch(string $playerId, string $visibilityCondition, array $parameters): array
    {
        // The number on the card is what the collection's page lists - never the finished ones (OpenCollectionItem)
        $open = OpenCollectionItem::condition('ci');
        $shown = $this->secretPuzzlesOnLists->sqlInCollections('ci', $playerId);

        $order = CollectionOrder::sql('c', 'owner');
        $beforeMain = CollectionOrder::sqlBeforeMain('c', 'owner');

        $query = <<<SQL
SELECT 
    c.id, 
    c.name, 
    c.description, 
    c.visibility, 
    c.type,
    c.icon,
    c.color,
    c.created_at,
    COALESCE(ci_counts.item_count, 0) as item_count,
    c.organization_id,
    o.name AS organization_name,
    {$beforeMain} AS before_main
FROM collection c
JOIN player owner ON owner.id = c.player_id
LEFT JOIN organization o ON o.id = c.organization_id
LEFT JOIN (
    SELECT ci.collection_id, COUNT(*) as item_count
    FROM collection_item ci
    WHERE ci.player_id = :playerId AND {$open}{$shown}
    GROUP BY ci.collection_id
) ci_counts ON c.id = ci_counts.collection_id
WHERE c.player_id = :playerId {$visibilityCondition}
ORDER BY {$order}
SQL;

        $collections = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                ...$parameters,
            ])
            ->fetchAllAssociative();

        $result = [];

        // Add regular collections
        foreach ($collections as $row) {
            /** @var array{
             *     id: string,
             *     name: string,
             *     description: string|null,
             *     visibility: string,
             *     type: string,
             *     icon: null|string,
             *     color: null|string,
             *     created_at: string,
             *     item_count: int,
             *     organization_id: null|string,
             *     organization_name: null|string,
             *     before_main: bool,
             * } $row
             */

            $result[] = new CollectionOverviewWithCount(
                collectionId: $row['id'],
                name: $row['name'],
                description: $row['description'],
                visibility: CollectionVisibility::from($row['visibility']),
                createdAt: new DateTimeImmutable($row['created_at']),
                itemCount: $row['item_count'],
                isSystemCollection: false,
                type: CollectionType::from($row['type']),
                icon: CollectionIcon::tryFrom($row['icon'] ?? ''),
                color: CollectionColor::tryFrom($row['color'] ?? ''),
                beforeMain: $row['before_main'],
                organizationId: $row['organization_id'],
                organizationName: $row['organization_name'],
            );
        }

        return $result;
    }
}
