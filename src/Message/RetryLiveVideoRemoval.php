<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Somebody could not be deleted at RealtimeKit when they were taken out of a room (RemoveFromLiveVideo) and may still be
 * connected there: tried again from the queue, with its retries (30 s, 2 min, 8 min, 30 min). Outside any transaction: one
 * RealtimeKit call.
 */
readonly final class RetryLiveVideoRemoval implements HandledOutsideTransaction
{
    public function __construct(
        public string $memberId,
    ) {
    }
}
