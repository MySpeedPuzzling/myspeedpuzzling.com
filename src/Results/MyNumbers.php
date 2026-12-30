<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The numbers on a player's own card of the page "Me" (Query\GetMyNumbers, docs/design-system/phone-bar.md "Me")
 */
readonly final class MyNumbers
{
    public function __construct(
        public int $solved,
        public int $thisMonth,
        public int $thisYear,
        public int $lastYear,
        // Points at 500 pieces; null without a rating, and for a player who left the rankings
        public null|int $rating,
        // In January the year is the month: last year says more
        public bool $isJanuary,
    ) {
    }

    /**
     * What stands third, the first that says something: the rating, this year, last year. Null: two numbers stand alone -
     * never a lock, an empty box or a second zero.
     *
     * @return null|'rating'|'this_year'|'last_year'
     */
    public function third(): null|string
    {
        return match (true) {
            $this->rating !== null => 'rating',
            $this->isJanuary === false && $this->thisYear > 0 => 'this_year',
            $this->isJanuary && $this->lastYear > 0 => 'last_year',
            default => null,
        };
    }
}
