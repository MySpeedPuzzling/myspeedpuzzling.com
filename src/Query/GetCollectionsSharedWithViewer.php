<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\SharedCollectionOverview;
use SpeedPuzzling\Web\Services\CollectionAccess;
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

        // What the collection's page lists for them - a number with the finished ones would give those away
        $open = OpenCollectionItem::joinedCondition('ci', 'c');

        $query = <<<SQL
SELECT
    cv.owner_id,
    owner.code AS owner_code,
    owner.name AS owner_name,
    owner.country AS owner_country,
    owner.avatar AS owner_avatar,
    cv.collection_id,
    c.name AS collection_name,
    c.type AS collection_type,
    CASE WHEN cv.collection_id IS NULL THEN owner.collection_icon ELSE c.icon END AS collection_icon,
    CASE WHEN cv.collection_id IS NULL THEN owner.collection_color ELSE c.color END AS collection_color,
    CASE
        WHEN cv.collection_id IS NULL THEN (
            SELECT COUNT(*) FROM collection_item ci
            WHERE ci.player_id = cv.owner_id AND ci.collection_id IS NULL
        )
        ELSE (
            SELECT COUNT(*) FROM collection_item ci
            WHERE ci.collection_id = cv.collection_id AND {$open}
        )
    END AS item_count
FROM collection_viewer cv
INNER JOIN player owner ON owner.id = cv.owner_id
LEFT JOIN collection c ON c.id = cv.collection_id
WHERE cv.viewer_id = :viewerId
    AND {$counts}
ORDER BY cv.added_at DESC, cv.id
SQL;

        $rows = $this->database->executeQuery($query, ['viewerId' => strtolower($viewerId)])->fetchAllAssociative();

        return array_map(static function (array $row): SharedCollectionOverview {
            /**
             * @var array{
             *     owner_id: string,
             *     owner_code: string,
             *     owner_name: null|string,
             *     owner_country: null|string,
             *     owner_avatar: null|string,
             *     collection_id: null|string,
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
            );
        }, $rows);
    }
}
