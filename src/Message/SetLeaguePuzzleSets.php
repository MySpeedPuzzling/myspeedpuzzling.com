<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\LeaguePuzzleSetEntry;

/**
 * The league's puzzle sets as a whole (docs/features/leagues/puzzle-plan.md "Sets"): either one set for the whole league
 * (every entry without a division) or one per division; the order gives the letters. Puzzles of the league's nights
 * only, or ones a set holds already. Planned places stay as they are - one with a puzzle that left the set shows as a
 * conflict.
 */
readonly final class SetLeaguePuzzleSets implements SerializedByLock
{
    /**
     * @param list<LeaguePuzzleSetEntry> $entries
     */
    public function __construct(
        public string $leagueId,
        public array $entries,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
