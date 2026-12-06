<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * The photos of ONE collection item of ONE player, for that player's own "Your copy" sheet
 * (docs/features/collections/home-collection/README.md "Photos of your copy"). Called only by CopyPhotoUrls, which
 * passes the signed-in player's id - so the object keys this reads are only ever made into URLs for their owner.
 *
 * One statement: the item (by its primary key, and only when it is the player's), its puzzle's name, and its photos (index
 * `custom_copy_photo_item_position`). Null when the item is not there or is somebody else's - the two are never told
 * apart; an empty list when it is the player's and has no photo.
 */
readonly final class GetOwnCopyPhotos
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return null|array{puzzle_id: string, puzzle_name: string, photos: list<array{id: string, path: string, thumbnail_path: string, caption: null|string}>}
     */
    public function ofCollectionItem(string $collectionItemId, string $playerId): null|array
    {
        if (Uuid::isValid($collectionItemId) === false || Uuid::isValid($playerId) === false) {
            return null;
        }

        $query = <<<SQL
SELECT ci.id AS collection_item_id, p.id AS puzzle_id, p.name AS puzzle_name, cp.id, cp.path, cp.thumbnail_path, cp.caption
FROM collection_item ci
INNER JOIN puzzle p ON p.id = ci.puzzle_id
LEFT JOIN copy_photo cp ON cp.collection_item_id = ci.id AND cp.player_id = ci.player_id
WHERE ci.id = :collectionItemId AND ci.player_id = :playerId
ORDER BY cp.position, cp.id
SQL;

        /** @var list<array{collection_item_id: string, puzzle_id: string, puzzle_name: string, id: null|string, path: null|string, thumbnail_path: null|string, caption: null|string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['collectionItemId' => $collectionItemId, 'playerId' => $playerId])
            ->fetchAllAssociative();

        if ($rows === []) {
            return null;
        }

        $photos = [];

        foreach ($rows as $row) {
            if ($row['id'] === null || $row['path'] === null || $row['thumbnail_path'] === null) {
                continue;
            }

            $photos[] = [
                'id' => $row['id'],
                'path' => $row['path'],
                'thumbnail_path' => $row['thumbnail_path'],
                'caption' => $row['caption'],
            ];
        }

        return [
            'puzzle_id' => $rows[0]['puzzle_id'],
            'puzzle_name' => $rows[0]['puzzle_name'],
            'photos' => $photos,
        ];
    }
}
