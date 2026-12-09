<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The on/off switches of Customize feed. A switch the player never touched is at its default; New puzzles and Day in
 * numbers would start off and introduce themselves once with a discovery card (D22) - they are not built in v1, so
 * they are not listed here (no dead controls).
 */
enum FeedCardKind: string
{
    case Photos = 'photos';
    case Records = 'records';
    case Milestones = 'milestones';
    case Wishlist = 'wishlist';
    case Events = 'events';
    case BeatYourTime = 'beat_your_time';

    public function enabledByDefault(bool $rankingOptedOut): bool
    {
        // Comparisons never reach people who opted out of them unless they turn it on (D2)
        return $this !== self::BeatYourTime || $rankingOptedOut === false;
    }
}
