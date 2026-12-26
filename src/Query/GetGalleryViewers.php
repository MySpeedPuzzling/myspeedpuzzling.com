<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryViewerOverview;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * The people an album is shared with, as its OWNER manages them (`gallery_sharing`, docs/features/galleries.md §6.2) -
 * the GetCollectionViewers pattern. Who opens the album is never decided here but in GalleryAccess.
 */
readonly final class GetGalleryViewers
{
    public function __construct(
        private Connection $database,
        private PrivateProfileAccess $privateProfileAccess,
    ) {
    }

    /**
     * Newest first. `seesProfile` = the owner's profile is public, or the person is on its allow list - a chosen person
     * of a private owner opens the album only then ("X won't see it", §3.2). An admin-imposed block is invisible to the
     * owner everywhere else, so it does not thin out this list either. A chosen person who is private to the owner (anybody
     * can choose a private player by their code) is a masked row: no name, country or picture (PrivateProfileAccess).
     *
     * @return list<GalleryViewerOverview>
     */
    public function of(string $galleryId, string $ownerId): array
    {
        if (Uuid::isValid($galleryId) === false || Uuid::isValid($ownerId) === false) {
            return [];
        }

        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('viewer');

        $query = <<<SQL
SELECT
    viewer.id AS player_id,
    viewer.code AS player_code,
    CASE WHEN {$isPrivate} THEN NULL ELSE viewer.name END AS player_name,
    CASE WHEN {$isPrivate} THEN NULL ELSE viewer.country END AS player_country,
    CASE WHEN {$isPrivate} THEN NULL ELSE viewer.avatar END AS player_avatar,
    {$isPrivate} AS is_private,
    (
        owner.is_private = false
        OR EXISTS (
            SELECT 1 FROM private_profile_viewer
            WHERE private_profile_viewer.owner_id = owner.id AND private_profile_viewer.viewer_id = viewer.id
        )
    ) AS sees_profile,
    gallery_viewer.added_at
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
         *     is_private: bool,
         *     sees_profile: bool,
         *     added_at: string,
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
            isPrivate: $row['is_private'],
            addedAt: new DateTimeImmutable($row['added_at']),
        ), $rows);
    }
}
