<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Whose preview card it is (docs/features/galleries.md §5.3) - also its directory in CardCache
 */
enum CardKind: string
{
    case Gallery = 'galleries';
    case EventPhotos = 'events';
    // A player's Puzzled share images (PuzzledCards) - kept under the player's id
    case Puzzled = 'puzzled';
}
