<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The top of the result page (docs/features/result-page.md), decided by RecapHeroBuilder: which words greet the player.
 * The template only prints and translates.
 */
readonly final class RecapHero
{
    public function __construct(
        // result_page.say.<say>.headline / .line
        public string $say,
        // Pieces per minute and person, one decimal; null = no time to count it from
        public null|float $ppm,
        // Seconds faster than the try before, for the player's own eyes
        public null|int $fasterThanLastTry,
        // Tries of this puzzle with a time, this one included
        public int $tries,
    ) {
    }
}
