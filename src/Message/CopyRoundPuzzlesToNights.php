<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\NightForPuzzles;

/**
 * "Copy these puzzles to other nights" of a league night (docs/features/leagues/puzzle-plan.md "One night's puzzles on
 * others"): each listed night then has exactly the night's puzzles - order, labels and how they are solved; Unboxed
 * stays as each night has it. All nights or none.
 */
readonly final class CopyRoundPuzzlesToNights implements SerializedByLocks
{
    /**
     * @param string $seen RoundPuzzleSet::signature() of the puzzles as the page showed them
     * @param non-empty-list<NightForPuzzles> $nights
     */
    public function __construct(
        public string $roundId,
        // The round's event, as the caller authorised it - the handler refuses a round of another event
        public string $competitionId,
        public string $seen,
        public array $nights,
        public string $actingPlayerId,
    ) {
    }

    /**
     * The first of all the events' keys, the others follow sorted: two copies crossing each other never wait in a circle
     */
    public function lockKey(): string
    {
        return min($this->keys());
    }

    public function moreLockKeys(): array
    {
        return $this->keys();
    }

    /**
     * @return non-empty-list<string>
     */
    private function keys(): array
    {
        return array_map(
            CompetitionParticipantsLock::key(...),
            [$this->competitionId, ...array_map(static fn (NightForPuzzles $night): string => $night->competitionId, $this->nights)],
        );
    }
}
