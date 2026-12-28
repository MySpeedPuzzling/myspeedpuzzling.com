<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One person's time on a puzzle beside a time raised as too slow: the time and what was expected of **that** person.
 */
readonly final class SuspiciousTimeCompared
{
    public function __construct(
        // The player, or the pair/team - one line each
        public string $personId,
        public string $playerId,
        public null|string $playerName,
        public string $playerCode,
        public bool $playerPrivate,
        public int $seconds,
        public int $expectedSeconds,
        public bool $raised = false,
    ) {
    }

    /**
     * How many times slower than expected (below 1: faster).
     */
    public function ratio(): float
    {
        return $this->seconds / $this->expectedSeconds;
    }
}
