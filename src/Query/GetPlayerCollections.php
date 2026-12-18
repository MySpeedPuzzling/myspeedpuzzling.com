<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionOrder;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;

readonly final class GetPlayerCollections
{
    public function __construct(
        private Connection $database,
        private CollectionAccess $collectionAccess,
    ) {
    }

    /**
     * In the owner's order - CollectionOrder::withMain() puts the main collection among them.
     *
     * The custom collections the current viewer may see (CollectionAccess): all of them for the owner, public ones
     * for guests and tokens without a player, plus the ones shared with a chosen viewer - in the same statement.
     *
     * @return array<CollectionOverview>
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

        $shared = CollectionAccess::sqlSharedCustomCollection('collection', ':viewerId');
        $collections = $this->fetch($playerId, "AND collection.organization_id IS NULL AND (collection.visibility = 'public' OR {$shared})", ['viewerId' => $viewerId]);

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
     * @return array<CollectionOverview>
     */
    public function byPlayerId(string $playerId, bool $includePrivate = true): array
    {
        // An organization's collection is listed only to its holder: anybody else would learn who is on its team
        // (organization-collections.md O13) - it shows on the organization's page
        return $this->fetch($playerId, $includePrivate ? '' : "AND collection.visibility = 'public' AND collection.organization_id IS NULL", []);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<CollectionOverview>
     */
    private function fetch(string $playerId, string $visibilityCondition, array $parameters): array
    {
        $order = CollectionOrder::sql('collection', 'owner');
        $beforeMain = CollectionOrder::sqlBeforeMain('collection', 'owner');

        $query = <<<SQL
SELECT
    collection.id,
    collection.name,
    collection.description,
    collection.visibility,
    collection.type,
    collection.icon,
    collection.color,
    collection.player_id,
    collection.organization_id,
    organization.name AS organization_name,
    {$beforeMain} AS before_main
FROM collection
JOIN player owner ON owner.id = collection.player_id
LEFT JOIN organization ON organization.id = collection.organization_id
WHERE collection.player_id = :playerId {$visibilityCondition}
ORDER BY {$order}
SQL;

        $data = $this->database
            ->executeQuery($query, [
                'playerId' => $playerId,
                ...$parameters,
            ])
            ->fetchAllAssociative();

        return array_map(static function (array $row): CollectionOverview {
            /** @var array{
             *     id: string,
             *     name: string,
             *     description: string|null,
             *     visibility: string,
             *     type: string,
             *     icon: null|string,
             *     color: null|string,
             *     player_id: string,
             *     organization_id: null|string,
             *     organization_name: null|string,
             *     before_main: bool,
             * } $row
             */

            return new CollectionOverview(
                playerId: $row['player_id'],
                collectionId: $row['id'],
                name: $row['name'],
                description: $row['description'],
                visibility: CollectionVisibility::from($row['visibility']),
                type: CollectionType::from($row['type']),
                icon: CollectionIcon::tryFrom($row['icon'] ?? ''),
                color: CollectionColor::tryFrom($row['color'] ?? ''),
                beforeMain: $row['before_main'],
                organizationId: $row['organization_id'],
                organizationName: $row['organization_name'],
            );
        }, $data);
    }
}
