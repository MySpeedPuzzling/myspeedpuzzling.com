<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What goes with a deleted event (GetEventDeletionFacts)
 */
readonly final class EventDeletionFacts
{
    public function __construct(
        public int $rounds,
        // Everybody on its list, also who does not come any more
        public int $people,
        // Results its organisers recorded - times players saved themselves stay in their profiles
        public bool $hasResults,
    ) {
    }
}
