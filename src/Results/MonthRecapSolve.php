<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One solve of a month recap (GetPlayerMonthRecap). `seconds` only where the time is the player's own (never an official
 * result's), `day` only where the solve knows its day, `image` and `photos` empty while the puzzle's picture is held back.
 */
readonly final class MonthRecapSolve
{
    /**
     * @param list<string> $photos the player's photos of it, the cover first
     */
    public function __construct(
        public string $puzzle,
        public null|string $brand,
        public int $pieces,
        public null|int $seconds,
        public null|int $day,
        public bool $solo,
        public bool $firstTry,
        public bool $personalBest,
        public bool $withoutClock,
        public null|string $image,
        public null|float $imageRatio,
        public array $photos,
    ) {
    }
}
