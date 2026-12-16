<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A player's month in two numbers and a few pictures (GetPlayerMonthSoFar)
 */
readonly final class PlayerMonthSoFar
{
    /**
     * @param list<string> $pictures the newest solves' puzzle pictures, oldest first
     */
    public function __construct(
        public DateTimeImmutable $month,
        public int $solves,
        public int $pieces,
        public array $pictures,
    ) {
    }
}
