<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a player's gallery takes its photos from (docs/features/galleries.md §2.1): the items the owner put in it
 * (an album), or every result of the owner shown to others (the photo wall, at most one per player - the partial
 * unique index `custom_gallery_one_photo_wall`). A later source (a year in puzzles) adds a case and a
 * GalleryPhotoSource; sharing, the token, the card and the access rule do not depend on it.
 */
enum GallerySource: string
{
    case Album = 'album';
    case PhotoWall = 'photo_wall';
}
