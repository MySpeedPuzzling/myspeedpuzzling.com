<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * A check-in waiting for a host in the attendance view (GetVenueAttendance), with the participants it may be
 */
readonly final class VenueWaitingCheckIn
{
    /**
     * @param list<VenueNameCandidate> $candidates who the typed name may be (exact first) - or, for "instead of", who
     *                                             they may replace
     * @param list<VenueWaitingTeam> $teams the partners they named, per pair/team round - one that is over is only told
     */
    public function __construct(
        public string $id,
        public string $typedName,
        public bool $signedIn,
        public null|string $insteadOfName,
        public array $candidates,
        public DateTimeImmutable $createdAt,
        // Somebody at the event has the typed name: a new person needs something that tells them apart
        public bool $nameTaken = false,
        public array $teams = [],
        // Who they are, unless the host has to say: a participant's id, VenueTeamPlanner::NEW_PERSON - null: not clear
        public null|string $suggested = null,
    ) {
    }

    public function isSubstitution(): bool
    {
        return $this->insteadOfName !== null;
    }

    /**
     * The people it may be whom nothing tells apart (VenueNameCandidate::alike())
     *
     * @param array<string, VenueCandidateFacts> $facts participant id => facts
     *
     * @return array<array-key, int> name => people
     */
    public function alike(array $facts): array
    {
        $people = $this->candidates;

        // The partners they named may be as alike
        foreach ($this->teams as $team) {
            foreach ($team->partners as $partner) {
                $people = [...$people, ...$partner->candidates];
            }
        }

        return VenueNameCandidate::alike($people, $facts);
    }

    /**
     * A guest typed the name of somebody on the list who has an account: they can only come in as a new person
     */
    public function belongsToAnAccount(): bool
    {
        return $this->signedIn === false
            && $this->insteadOfName === null
            && array_any($this->candidates, static fn (VenueNameCandidate $candidate): bool => $candidate->linked);
    }

    /**
     * The rounds whose partners a host can still say
     *
     * @return list<VenueWaitingTeam>
     */
    public function teamsToAnswer(): array
    {
        return array_values(array_filter($this->teams, static fn (VenueWaitingTeam $team): bool => $team->ended === false));
    }

    /**
     * The round they wait for at the door has started without them
     */
    public function runningRound(): null|string
    {
        return array_find($this->teams, static fn (VenueWaitingTeam $team): bool => $team->running)?->roundName;
    }
}
