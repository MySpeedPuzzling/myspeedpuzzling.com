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
    // A result's story card (ResultStoryCard, docs/features/home-feed/phase-3-reactions-share.md) - kept under the time's id
    case ResultStory = 'result-story';
    // A profile link's preview card (docs/features/profile-link.md) - kept under the player's id
    case Profile = 'profiles';
}
