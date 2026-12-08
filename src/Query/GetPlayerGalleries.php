<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\GalleryOverview;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * A player's albums (docs/features/galleries.md §5.1) - for their owner only (`my_galleries`, the "Add to gallery"
 * modal): no other player, no photo shown to anybody else, so no block or masking rule applies. One statement. The
 * photo wall is GetGallery::photoWallOf()'s; "Shared with you" and the profile's row come with G3.
 */
readonly final class GetPlayerGalleries
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Newest change first
     *
     * @param bool $ownerIsPrivate the signed-in owner's own setting (their profile) - whether a link works for them
     * @param list<string> $askedResultIds results the "Add to gallery" modal adds: how many of them each album holds
     * @return list<GalleryOverview>
     */
    public function ownedBy(string $ownerId, bool $ownerIsPrivate, array $askedResultIds = []): array
    {
        if (Uuid::isValid($ownerId) === false) {
            return [];
        }

        $asked = array_values(array_filter(array_map(strtolower(...), $askedResultIds), Uuid::isValid(...)));
        $album = GallerySource::Album->value;
        // D3 on read: a result the owner was edited out of shows no photo of theirs, not even as the cover
        $ownersOwn = ResultPhotosVisibility::sqlEditableBy('pst', ':ownerId');

        $query = <<<SQL
SELECT
    g.id,
    g.title,
    g.visibility,
    g.link_shared_while_private,
    g.hidden_by_moderators_at IS NOT NULL AS hidden_by_moderators,
    g.link_stopped_at IS NOT NULL AS link_stopped,
    (SELECT COUNT(*) FROM gallery_item gi WHERE gi.gallery_id = g.id) AS items,
    (
        SELECT pst.finished_puzzle_photo
        FROM gallery_item gi
        JOIN puzzle_solving_time pst ON pst.id = gi.puzzle_solving_time_id
        WHERE gi.gallery_id = g.id
            AND pst.finished_puzzle_photo IS NOT NULL
            AND {$ownersOwn}
        ORDER BY (gi.puzzle_solving_time_id = g.cover_solving_time_id) IS TRUE DESC, gi.sort, gi.added_at
        LIMIT 1
    ) AS cover_path,
    (
        SELECT COUNT(*) FROM gallery_item gi
        WHERE gi.gallery_id = g.id AND gi.puzzle_solving_time_id = ANY(CAST(:asked AS UUID[]))
    ) AS contains_asked
FROM gallery g
WHERE g.owner_id = :ownerId
    AND g.source = '{$album}'
ORDER BY g.updated_at DESC, g.id DESC
SQL;

        /**
         * @var list<array{
         *     id: string,
         *     title: null|string,
         *     visibility: string,
         *     link_shared_while_private: bool,
         *     hidden_by_moderators: bool,
         *     link_stopped: bool,
         *     items: int|string,
         *     cover_path: null|string,
         *     contains_asked: int|string,
         * }> $rows
         */
        $rows = $this->database->fetchAllAssociative($query, [
            'ownerId' => strtolower($ownerId),
            'asked' => '{' . implode(',', $asked) . '}',
        ]);

        return array_map(static function (array $row) use ($ownerIsPrivate): GalleryOverview {
            $visibility = GalleryVisibility::from($row['visibility']);

            return new GalleryOverview(
                galleryId: $row['id'],
                title: (string) $row['title'],
                visibility: $visibility,
                linkSharedWhilePrivate: $row['link_shared_while_private'],
                ownerIsPrivate: $ownerIsPrivate,
                hiddenByModerators: $row['hidden_by_moderators'],
                linkStopped: $row['link_stopped'] && $visibility === GalleryVisibility::OnlyMe,
                items: (int) $row['items'],
                coverPath: $row['cover_path'],
                containsAsked: (int) $row['contains_asked'],
            );
        }, $rows);
    }
}
