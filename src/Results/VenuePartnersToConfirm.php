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
     * @param list<VenueWaitingTeam> $teams the rounds to confirm - none that is over: its question goes by itself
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
     * A round that runs now - each is a question of its own (GetVenueAttendance)
     */
    public function isUrgent(): bool
    {
        return array_any($this->teams, static fn (VenueWaitingTeam $team): bool => $team->running);
    }

    /**
     * Their row in the list: one check-in may stand there more than once, for a round that runs and for those to come
     */
    public function key(): string
    {
        return count($this->teams) === 1 && $this->teams[0]->isAQuestionOfItsOwn() ? $this->requestId . '-' . $this->teams[0]->roundId : $this->requestId;
    }

    /**
     * @return list<string> what an answer to this question is about (ConfirmVenuePartners::$roundIds)
     */
    public function roundIds(): array
    {
        return array_map(static fn (VenueWaitingTeam $team): string => $team->roundId, $this->teams);
    }

    /**
     * One name in one round and nothing clear about it: a button for each person it may be answers it with one tap
     */
    public function singleQuestion(): null|VenueWaitingTeam
    {
        $team = count($this->teams) === 1 && count($this->teams[0]->partners) === 1 ? $this->teams[0] : null;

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

        foreach ($this->teams as $team) {
            foreach ($team->partners as $partner) {
                $people = [...$people, ...$partner->candidates];
            }
        }

        return VenueNameCandidate::alike($people, $facts);
    }
}
