<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Ask the players who solved the puzzle (docs/features/home-feed/phase-5-puzzle-qa.md "Waves"): wave 1 not routed (handled
 * at once, its own transaction, right after the question committed), wave 2 delayed 24 hours on `async`. One wave of a
 * question at a time.
 */
readonly final class RoutePuzzleQuestion implements SerializedByLock
{
    public function __construct(
        public string $questionId,
        public int $wave,
    ) {
    }

    public function lockKey(): string
    {
        return 'puzzle-qa:' . strtolower($this->questionId);
    }
}
