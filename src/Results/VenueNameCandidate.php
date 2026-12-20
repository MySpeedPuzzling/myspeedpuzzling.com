<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Query\GetVenueNameCandidates;

/**
 * A participant of the event whose name matches what somebody typed at the online venue (VenueNameMatcher). Never
 * shown to the guest - the host's attendance view names them.
 *
 * @phpstan-import-type VenuePerson from GetVenueNameCandidates
 */
readonly final class VenueNameCandidate
{
    public function __construct(
        public string $participantId,
        public string $name,
        // Linked to a MySpeedPuzzling account - a name alone never opens it
        public bool $linked,
        // Already used: checked in, the link confirmed, an online entry, a check-in taken back / declined before, or every round
        // given to a substitute
        public bool $used,
        // Going (not removed, not on the waitlist)
        public bool $going,
        // Checked in now
        public bool $arrived = false,
        // A check-in as them was taken back or declined before
        public bool $turnedAway = false,
        // A co-puzzler picked an account for this place, and it has not answered yet
        public bool $invited = false,
    ) {
    }

    /**
     * @param VenuePerson $person
     */
    public static function of(array $person): self
    {
        return new self($person['id'], $person['name'], $person['linked'], $person['used'], $person['going'], $person['arrived'], $person['turnedAway'], $person['invited']);
    }

    /**
     * The one case a typed name lets somebody in at once (venue.md §3): not linked, not kept for an invited account, not used,
     * going
     */
    public function isFree(): bool
    {
        return $this->linked === false && $this->invited === false && $this->used === false && $this->going;
    }

    /**
     * The people among them whom neither the name nor the organiser's list tells apart (two of one name, no country, number
     * or table): how many for each name, and nothing while every one of them differs
     *
     * @param list<self> $candidates
     * @param array<string, VenueCandidateFacts> $facts participant id => facts
     *
     * @return array<array-key, int> name => people
     */
    public static function alike(array $candidates, array $facts): array
    {
        $groups = [];

        foreach (array_column($candidates, null, 'participantId') as $candidate) {
            $known = $facts[$candidate->participantId] ?? null;
            $key = serialize([
                mb_strtolower(trim($candidate->name)),
                $candidate->linked,
                $candidate->used,
                $candidate->arrived,
                $candidate->turnedAway,
                $candidate->invited,
                $known?->country?->name,
                $known?->externalId,
                $known?->replacedBy,
                $known->rounds ?? [],
            ]);
            $groups[$key] = ['name' => $groups[$key]['name'] ?? $candidate->name, 'count' => ($groups[$key]['count'] ?? 0) + 1];
        }

        return array_column(array_filter($groups, static fn (array $group): bool => $group['count'] > 1), 'count', 'name');
    }
}
