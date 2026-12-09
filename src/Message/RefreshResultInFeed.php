<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Home's feed log (docs/features/home-feed/phase-2-feed.md "Write path"): queued by a sync domain event handler, handled
 * asynchronously - nothing of the feed runs in the request that saved the result
 */
readonly final class RefreshResultInFeed
{
    public function __construct(
        public string $solvingTimeId,
    ) {
    }
}
