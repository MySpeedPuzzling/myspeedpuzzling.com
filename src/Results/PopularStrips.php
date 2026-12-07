<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The strips of the popular view as the page may show them now (after the read-time guard). Trending with fewer than
 * PopularPuzzles::STRIP_MIN_ITEMS cards comes empty - the page shows no empty or near-empty strip.
 */
readonly final class PopularStrips
{
    /**
     * @param list<PopularStripPuzzle> $trending
     * @param list<PopularEventStrip> $eventsThisWeek
     */
    public function __construct(
        public array $trending,
        public array $eventsThisWeek,
    ) {
    }

    public static function none(): self
    {
        return new self([], []);
    }
}
