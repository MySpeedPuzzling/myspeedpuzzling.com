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
     * @param list<VenueWaitingTeam> $teams the partners they named, per pair/team round that has not started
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
     * The people it may be whom neither the name nor the organiser's list tells apart (two of one name, no country, number
     * or table): how many for each name, and nothing while every one of them differs
     *
     * @param array<string, VenueCandidateFacts> $facts participant id => facts
     *
     * @return array<array-key, int> name => people
     */
    public function alike(array $facts): array
    {
        $groups = [];
        $people = array_column($this->candidates, null, 'participantId');

        // The partners they named may be as alike
        foreach ($this->teams as $team) {
            foreach ($team->partners as $partner) {
                $people += array_column($partner->candidates, null, 'participantId');
            }
        }

        foreach ($people as $candidate) {
            $known = $facts[$candidate->participantId] ?? null;
            $key = serialize([
                mb_strtolower(trim($candidate->name)),
                $candidate->linked,
                $candidate->used,
                $known?->country?->name,
                $known?->externalId,
                $known?->replacedBy,
                $known->rounds ?? [],
            ]);
            $groups[$key] = ['name' => $groups[$key]['name'] ?? $candidate->name, 'count' => ($groups[$key]['count'] ?? 0) + 1];
        }

        return array_column(array_filter($groups, static fn (array $group): bool => $group['count'] > 1), 'count', 'name');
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
}
