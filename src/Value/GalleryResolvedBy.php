<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a page or handler reached a gallery (docs/features/galleries.md §3.2). By its share token (`/g/`, the gallery
 * page, the card) a `link` gallery opens for anybody the matrix lets in; by its id (the owner's routes, a report) a
 * `link` gallery is its owner's and the admins' only - knowing the uuid never opens it.
 */
enum GalleryResolvedBy
{
    case Token;
    case Id;
}
