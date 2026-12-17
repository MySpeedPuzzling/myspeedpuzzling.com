<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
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
        $collections = $this->fetch($playerId, "AND (collection.visibility = 'public' OR {$shared})", ['viewerId' => $viewerId]);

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
        return $this->fetch($playerId, $includePrivate ? '' : "AND visibility = 'public'", []);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<CollectionOverview>
     */
    private function fetch(string $playerId, string $visibilityCondition, array $parameters): array
    {
        $query = <<<SQL
SELECT id, name, description, visibility, type, icon, color, created_at, player_id
FROM collection
WHERE player_id = :playerId {$visibilityCondition}
ORDER BY created_at DESC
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
             *     created_at: string,
             *     player_id: string,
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
            );
        }, $data);
    }
}
