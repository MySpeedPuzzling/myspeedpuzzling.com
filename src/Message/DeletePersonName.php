<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * An admin deletes a participant's name for good, on the person's formal request (docs/features/competitions-management/
 * hidden-names.md "Deleting a name"). It cannot be undone. The time, the place and the pairs/teams stay.
 */
readonly final class DeletePersonName implements SerializedByLocks
{
    /**
     * @param list<string> $places NamePlace::reference() of the places the admin ticked - those that are certainly the
     *        person's go without asking
     * @param list<string> $competitionIds the other events and the rankings among the places: their locks are taken
     * @param list<string> $leagueIds
     */
    public function __construct(
        public string $competitionId,
        public string $participantId,
        public string $actingPlayerId,
        public array $places,
        public array $competitionIds = [],
        public array $leagueIds = [],
    ) {
    }

    /**
     * League first, then the events - the one lock order (LeagueLock)
     */
    public function lockKey(): string
    {
        return $this->leagueIds !== [] ? LeagueLock::key(min($this->leagueIds)) : CompetitionParticipantsLock::key($this->competitionId);
    }

    public function moreLockKeys(): array
    {
        return [
            CompetitionParticipantsLock::key($this->competitionId),
            ...array_map(CompetitionParticipantsLock::key(...), $this->competitionIds),
            ...array_map(LeagueLock::key(...), $this->leagueIds),
        ];
    }
}
