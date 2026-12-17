<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Daily (myspeedpuzzling:prune-live-video-names): the people of the live video rooms of events that ended this many days
 * ago are deleted at RealtimeKit, which keeps them - with their names - until somebody does
 * (docs/features/online-competitions/venue.md §2.7). Waits for the API, so outside a transaction.
 */
readonly final class PruneLiveVideoNames implements HandledOutsideTransaction
{
    public function __construct(
        public int $daysAfterEvent,
    ) {
    }
}
