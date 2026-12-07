<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use SpeedPuzzling\Web\Results\GalleryView;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;

/**
 * An album's finishes (docs/features/galleries.md §2.3), in the owner's order. Re-checked when read (D3): a result
 * that is no longer the owner's own - they were edited out of its pair/team after adding it - is not a candidate.
 */
readonly final class AlbumItemsSource implements GalleryPhotoSource
{
    public function candidates(): string
    {
        $ownersOwn = ResultPhotosVisibility::sqlEditableBy('pst', ':ownerId');

        return <<<SQL
SELECT gallery_item.puzzle_solving_time_id AS id, gallery_item.sort AS item_sort
FROM gallery_item
JOIN puzzle_solving_time pst ON pst.id = gallery_item.puzzle_solving_time_id
WHERE gallery_item.gallery_id = :galleryId
    AND pst.finished_puzzle_photo IS NOT NULL
    AND {$ownersOwn}
SQL;
    }

    public function parameters(GalleryView $gallery): array
    {
        return ['galleryId' => strtolower($gallery->galleryId)];
    }

    public function order(): string
    {
        return 'photo.item_sort, photo.id, photo.position';
    }
}
