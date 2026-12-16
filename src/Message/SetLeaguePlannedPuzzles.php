<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\LeaguePlannedPuzzleChoice;

/**
 * Places of the puzzle plan picked by hand (docs/features/leagues/puzzle-plan.md "Changing a place"): each gets its
 * puzzle - or is emptied - and "Shuffle" leaves it from then on. A conflict is the organiser's decision and is saved; a
 * place with a result, or a night that is not the team's, is refused.
 */
readonly final class SetLeaguePlannedPuzzles implements SerializedByLock
{
    /**
     * @param list<LeaguePlannedPuzzleChoice> $choices
     */
    public function __construct(
        public string $leagueId,
        public array $choices,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
