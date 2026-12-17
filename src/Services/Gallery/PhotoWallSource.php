<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Results\GalleryView;

/**
 * The photo wall (docs/features/galleries.md §2.1, §3.2): every result the owner took part in (tracked or as a
 * pair/team member) - the same results as their photo grid (`player_photos`), so every photo they show to others later
 * joins the link. Newest result first. A pair/team result the owner hid from their profile is not on the link either
 * (docs/features/result-photos.md "Hide from my profile").
 */
readonly final class PhotoWallSource implements GalleryPhotoSource
{
    public function candidates(): string
    {
        $results = GetSharedResultPhotos::sqlPlayerResults();

        return <<<SQL
SELECT wall.id, NULL::int AS item_sort
FROM (
{$results}
) wall
WHERE wall.hidden_from_profile = false
SQL;
    }

    public function parameters(GalleryView $gallery): array
    {
        return GetSharedResultPhotos::playerParameters(strtolower($gallery->ownerId));
    }

    public function order(): string
    {
        return 'photo.solved_at DESC, photo.tracked_at DESC, photo.id DESC, photo.position';
    }
}
