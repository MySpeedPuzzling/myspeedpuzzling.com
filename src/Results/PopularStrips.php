<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The strips of the popular view as the page may show them now (after the read-time guard). A puzzle strip with fewer
 * than PopularPuzzles::STRIP_MIN_ITEMS items comes empty - the page shows no empty or near-empty strip.
 */
readonly final class PopularStrips
{
    /**
     * @param list<PopularEventStrip> $eventsThisWeek
     * @param list<PopularStripPuzzle> $rising
     * @param list<PopularStripPuzzle> $newInCatalogue
     * @param list<PopularStripPuzzle> $mostWanted
     */
    public function __construct(
        public array $eventsThisWeek,
        public array $rising,
        public array $newInCatalogue,
        public array $mostWanted,
    ) {
    }

    public static function none(): self
    {
        return new self([], [], [], []);
    }
}
