<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * "Who solved these?" for many of the player's results at once (docs/features/my-data.md "Many at once: who solved
 * them"): each becomes a pair/team with these people, or solo. Answers with a WhoSolvedOutcome.
 *
 * Every result is an edit of its own (EditPuzzleSolvingTime, its own transaction) - what is done stays done when a
 * later one fails, and nothing waits behind fifty results' locks. One at a time per player: a double submit finds the
 * first one's results changed already.
 */
readonly final class ChangeWhoSolvedResults implements SerializedByLock, HandledOutsideTransaction
{
    /**
     * @param list<string> $timeIds
     * @param list<string> $groupPlayers `#CODE` or a guest's name, without the player; empty = solo
     */
    public function __construct(
        public string $playerId,
        public array $timeIds,
        public array $groupPlayers,
        public null|string $teamName = null,
    ) {
    }

    public function lockKey(): string
    {
        return 'who-solved-results-' . strtolower($this->playerId);
    }
}
