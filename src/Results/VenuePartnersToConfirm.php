<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Somebody who is in at the online venue and whose pair or team waits for a host's word, in the attendance view
 * (GetVenueAttendance, docs/features/online-competitions/venue-parts.md §9)
 */
readonly final class VenuePartnersToConfirm
{
    /**
     * @param list<VenueWaitingTeam> $teams the rounds to confirm - also those that began unanswered
     */
    public function __construct(
        // Their check-in (ConfirmVenuePartners)
        public string $requestId,
        // The organiser's name for them
        public string $name,
        public array $teams,
    ) {
    }

    /**
     * @return list<VenueWaitingTeam>
     */
    public function stillToCome(): array
    {
        return array_values(array_filter($this->teams, static fn (VenueWaitingTeam $team): bool => $team->begun === false));
    }

    /**
     * One name in one round and nothing clear about it: a button for each person it may be answers it with one tap
     */
    public function singleQuestion(): null|VenueWaitingTeam
    {
        $teams = $this->stillToCome();
        $team = count($teams) === 1 && count($teams[0]->partners) === 1 ? $teams[0] : null;

        return $team !== null && array_any($team->partners, static fn (VenueNamedPartner $partner): bool => $partner->suggested === null && $partner->candidates !== []) ? $team : null;
    }

    /**
     * @param array<string, VenueCandidateFacts> $facts participant id => facts
     *
     * @return array<array-key, int> name => people nothing tells apart
     */
    public function alike(array $facts): array
    {
        $people = [];

        foreach ($this->stillToCome() as $team) {
            foreach ($team->partners as $partner) {
                $people = [...$people, ...$partner->candidates];
            }
        }

        return VenueNameCandidate::alike($people, $facts);
    }
}
