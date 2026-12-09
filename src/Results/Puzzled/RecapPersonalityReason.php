<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * Why a player got their personality, in their own numbers (the payload's `habitCounts` of the habit that won,
 * YearRecapPersonResults::sqlHabitCounts()): `count` solves showing the habit out of `of` - "12 of your 40 puzzles were
 * at events". Explorer: `count` = brands; steady: `count` = active months of the 12. Only when the count is above 0.
 */
readonly final class RecapPersonalityReason
{
    public function __construct(
        public int $count,
        public int $of,
    ) {
    }

    /**
     * The count as a whole percent of `of` (weekender: "68 % of your puzzles"), never 0 for a count above 0, never
     * above 100
     */
    public function percent(): int
    {
        if ($this->of <= 0) {
            return 0;
        }

        return max(1, min(100, (int) round(100 * $this->count / $this->of)));
    }
}
