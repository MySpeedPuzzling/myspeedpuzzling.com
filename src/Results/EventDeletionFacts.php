<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What goes with a deleted event (GetEventDeletionFacts)
 */
readonly final class EventDeletionFacts
{
    public function __construct(
        public int $rounds = 0,
        // Everybody on its list, also who does not come any more
        public int $people = 0,
        // Results its organisers recorded - times players saved themselves stay in their profiles
        public bool $hasResults = false,
        // Some of them are public
        public bool $hasPublishedResults = false,
    ) {
    }
}
