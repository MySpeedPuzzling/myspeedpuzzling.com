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
     * The first of all the keys, the others follow sorted (LockUntilCommittedMiddleware): the leagues, then the events - the
     * one lock order (LeagueLock) - and two deletions never wait for each other crosswise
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
     * Whether what is stored of this event or ranking may be written: its lock is held
     */
    public function locks(null|string $competitionId, null|string $leagueId): bool
    {
        return ($competitionId === null || in_array(CompetitionParticipantsLock::key($competitionId), $this->keys(), true))
            && ($leagueId === null || in_array(LeagueLock::key($leagueId), $this->keys(), true));
    }

    /**
     * @return non-empty-list<string>
     */
    private function keys(): array
    {
        return [
            ...array_map(LeagueLock::key(...), $this->leagueIds),
            ...array_map(CompetitionParticipantsLock::key(...), $this->competitionIds),
            CompetitionParticipantsLock::key($this->competitionId),
        ];
    }
}
