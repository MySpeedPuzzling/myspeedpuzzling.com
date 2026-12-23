<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\CollectionLibrarianOverview;
use SpeedPuzzling\Web\Results\LookedAfterCollection;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\OpenCollectionItem;

/**
 * Librarians of the organizations' collections (docs/features/collections/organization-collections.md O23): the team's
 * list of one collection, and a player's own list of what they look after. What a librarian may do is CollectionAccess's.
 */
readonly final class GetCollectionLibrarians
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * For the organization's team only - the caller checks it; nobody else ever learns who the librarians are. A player
     * private to the team member looking is masked.
     *
     * @return list<CollectionLibrarianOverview> the first chosen first
     */
    public function ofCollection(string $collectionId): array
    {
        if (Uuid::isValid($collectionId) === false) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('librarian');

        /** @var list<array{collection_librarian_id: string, player_id: null|string, player_code: string, player_name: null|string, player_avatar: null|string, is_private: bool}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT
    collection_librarian.id AS collection_librarian_id,
    CASE WHEN {$isPrivate} THEN NULL ELSE librarian.id END AS player_id,
    librarian.code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE librarian.name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE librarian.avatar END AS player_avatar,
    {$isPrivate} AS is_private
FROM collection_librarian
INNER JOIN player librarian ON librarian.id = collection_librarian.player_id
WHERE collection_librarian.collection_id = :collectionId
ORDER BY collection_librarian.added_at, collection_librarian.id
SQL, ['collectionId' => $collectionId])->fetchAllAssociative();

        return array_map(static fn (array $row): CollectionLibrarianOverview => new CollectionLibrarianOverview(
            collectionLibrarianId: $row['collection_librarian_id'],
            playerId: $row['player_id'],
            playerCode: $row['player_code'],
            playerName: $row['player_name'],
            playerAvatar: $row['player_avatar'],
            isPrivate: $row['is_private'],
        ), $rows);
    }

    /**
     * The collections this player looks after, for themselves - also of a draft organization (they work in it).
     *
     * @return list<LookedAfterCollection>
     */
    public function lookedAfterBy(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $open = OpenCollectionItem::joinedCondition('ci', 'c');

        /** @var list<array{id: string, name: string, type: string, icon: null|string, color: null|string, organization_name: string, item_count: int}> $rows */
        $rows = $this->database->executeQuery(<<<SQL
SELECT
    c.id,
    c.name,
    c.type,
    c.icon,
    c.color,
    o.name AS organization_name,
    (SELECT COUNT(*) FROM collection_item ci WHERE ci.collection_id = c.id AND {$open}) AS item_count
FROM collection_librarian
INNER JOIN collection c ON c.id = collection_librarian.collection_id
INNER JOIN organization o ON o.id = c.organization_id
WHERE collection_librarian.player_id = :playerId
ORDER BY o.name, c.name, c.id
SQL, ['playerId' => $playerId])->fetchAllAssociative();

        return array_map(static fn (array $row): LookedAfterCollection => new LookedAfterCollection(
            collectionId: $row['id'],
            collectionName: $row['name'],
            organizationName: $row['organization_name'],
            itemCount: $row['item_count'],
            look: CollectionLook::fromStored($row['type'], $row['icon'], $row['color']),
        ), $rows);
    }
}
