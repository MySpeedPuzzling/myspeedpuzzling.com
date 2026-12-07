<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Gallery;

use SpeedPuzzling\Web\Results\GalleryView;

/**
 * Where a player's gallery takes its photos from (docs/features/galleries.md §2.1) - only the candidates: the results
 * that may be listed, as a CTE body for GetSharedResultPhotos, which applies every visibility rule to them. Sharing,
 * the token, the card, the viewer and reports do not depend on the source; a later source (a year in puzzles) is one
 * more class, picked by GallerySource (GalleryPhotoSources).
 */
interface GalleryPhotoSource
{
    /**
     * SQL selecting `id` (puzzle_solving_time ids, only results with a cover) and `item_sort` (the source's own order,
     * NULL where it has none). May use the bound `:ownerId` (lower-case uuid) besides parameters().
     */
    public function candidates(): string;

    /**
     * @return array<string, string>
     */
    public function parameters(GalleryView $gallery): array;

    /**
     * ORDER BY over the listed `photo` rows (columns of `shown` plus `path`, `position`)
     */
    public function order(): string;
}
