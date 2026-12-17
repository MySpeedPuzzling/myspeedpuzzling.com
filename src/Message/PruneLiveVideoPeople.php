<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Daily (myspeedpuzzling:prune-live-video-people): the people of the live video rooms of events that ended this many days
 * ago are deleted at RealtimeKit, which keeps them - a random number each, never a name - until somebody does
 * (docs/features/online-competitions/venue.md §2.8). Waits for the API, so outside a transaction.
 */
readonly final class PruneLiveVideoPeople implements HandledOutsideTransaction
{
    public function __construct(
        public int $daysAfterEvent,
    ) {
    }
}
