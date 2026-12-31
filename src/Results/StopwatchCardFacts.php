<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a stopwatch's card on the lock screen says beside the clock (Services\LiveCard\StopwatchCards). Read by
 * assets/live_card.js under these names.
 */
readonly final class StopwatchCardFacts
{
    public function __construct(
        // The player's own name for the stopwatch, it goes before its puzzle's
        public null|string $name,
        // "Autumn Market, 1000 pieces"
        public string $title,
        public string $shortTitle,
        public null|int $bestSeconds,
        public null|int $stoppedAtMs,
    ) {
    }
}
