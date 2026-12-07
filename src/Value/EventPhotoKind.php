<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The two tabs of an event's Photos page (docs/features/galleries.md §2.1): photos the organiser team uploads
 * (`Official`, no player credit) and photos any signed-in player uploads (`Community`, credited to the uploader).
 */
enum EventPhotoKind: string
{
    case Official = 'official';
    case Community = 'community';
}
