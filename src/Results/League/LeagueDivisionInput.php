<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

/**
 * A league division (shown as "division").
 */
readonly final class LeagueDivisionInput
{
    public function __construct(
        public string $id,
        public string $name,
        // The mark in tight spaces (moving-divisions.md Part 1) - null = none set
        public null|string $shortName = null,
    ) {
    }
}
