<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryViewerOverview;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * The people an album is shared with, as its OWNER manages them (`gallery_sharing`, docs/features/galleries.md §6.2) -
 * the GetCollectionViewers pattern. Who opens the album is never decided here but in GalleryAccess.
 */
readonly final class GetGalleryViewers
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Newest first. `seesProfile` = the owner's profile is public, or the person is on its allow list - a chosen person
     * of a private owner opens the album only then ("X won't see it", §3.2). An admin-imposed block is invisible to the
     * owner everywhere else, so it does not thin out this list either.
     *
     * @return list<GalleryViewerOverview>
     */
    public function of(string $galleryId, string $ownerId): array
    {
        if (Uuid::isValid($galleryId) === false || Uuid::isValid($ownerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT
    viewer.id AS player_id,
    viewer.code AS player_code,
    viewer.name AS player_name,
    viewer.country AS player_country,
    viewer.avatar AS player_avatar,
    (
        owner.is_private = false
        OR EXISTS (
            SELECT 1 FROM private_profile_viewer
            WHERE private_profile_viewer.owner_id = owner.id AND private_profile_viewer.viewer_id = viewer.id
        )
    ) AS sees_profile
FROM gallery_viewer
INNER JOIN player viewer ON viewer.id = gallery_viewer.viewer_id
INNER JOIN player owner ON owner.id = gallery_viewer.owner_id
WHERE gallery_viewer.gallery_id = :galleryId
    AND gallery_viewer.owner_id = :ownerId
ORDER BY gallery_viewer.added_at DESC, viewer.code
SQL;

        /**
         * @var list<array{
         *     player_id: string,
         *     player_code: string,
         *     player_name: null|string,
         *     player_country: null|string,
         *     player_avatar: null|string,
         *     sees_profile: bool,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'galleryId' => strtolower($galleryId),
            'ownerId' => strtolower($ownerId),
        ]);

        return array_map(static fn (array $row): GalleryViewerOverview => new GalleryViewerOverview(
            playerId: $row['player_id'],
            playerCode: $row['player_code'],
            playerName: $row['player_name'],
            playerCountry: CountryCode::fromCode($row['player_country']),
            playerAvatar: $row['player_avatar'],
            seesProfile: $row['sees_profile'],
        ), $rows);
    }
}
