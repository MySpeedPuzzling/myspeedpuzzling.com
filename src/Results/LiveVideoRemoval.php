<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What RemoveFromLiveVideo did: how many participants were deleted at RealtimeKit, and how many could not be - those
 * people may still be connected; they are tried again from the queue (RetryLiveVideoRemoval), or at once by asking again
 */
readonly final class LiveVideoRemoval
{
    public function __construct(
        public int $removed = 0,
        public int $failed = 0,
    ) {
    }
}
