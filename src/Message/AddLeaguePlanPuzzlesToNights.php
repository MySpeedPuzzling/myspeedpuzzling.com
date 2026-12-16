<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Add the puzzles to the nights" of the puzzle plan (docs/features/leagues/puzzle-plan.md "The nights"): every listed
 * night that lacks a planned puzzle gets its teams' set on top of what it holds (SetCompetitionRoundPuzzles - nothing is
 * taken away), each team solves one of them (EditCompetitionRound) and the order follows the plan's letters
 * (ArrangeRoundPuzzles). All nights or none. League first, then the events (the one lock order).
 */
readonly final class AddLeaguePlanPuzzlesToNights implements SerializedByLocks
{
    /**
     * @param array<string, string> $nights round id => its event, as the caller saw them
     * @param null|string $actingPlayerId null = the internal API (trusted)
     */
    public function __construct(
        public string $leagueId,
        public array $nights,
        public null|string $actingPlayerId,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }

    public function moreLockKeys(): array
    {
        return array_values(array_unique(array_map(CompetitionParticipantsLock::key(...), array_values($this->nights))));
    }
}
