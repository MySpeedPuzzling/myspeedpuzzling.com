<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What a host reads about a solve recorded in advance before they put a pair or team together (GetVenueSolvedAhead)
 */
readonly final class VenueSolvedAhead
{
    /**
     * @param array<string, array<string, array{inTeam: bool, alone: bool, together: bool}>> $places round id => participant id =>
     *     in a pair/team there, one with a recording (`together`), a recording on their own place (`alone`)
     */
    public function __construct(
        private array $places,
    ) {
    }

    /**
     * @param array<array-key, string> $askers who named the partners: participant id => name - several while a host has not said
     * @param array<int, VenueNamedPartner> $partners
     *
     * @return list<array{counts: bool, name: string, with: string}> `counts`: whoever joins them counts as having solved it, else
     *     their solve counts for nothing in the pair/team of `with`
     */
    public function reasons(string $roundId, array $askers, array $partners): array
    {
        $places = $this->places[$roundId] ?? [];
        $reasons = [];
        $candidates = [];

        foreach ($partners as $partner) {
            foreach ($partner->candidates as $candidate) {
                $candidates[$candidate->participantId] = $candidate->name;
            }
        }

        foreach ($candidates as $id => $name) {
            $place = $places[$id] ?? null;

            if ($place !== null && $place['together']) {
                $reasons[] = ['counts' => true, 'name' => $name, 'with' => ''];
            } elseif ($place !== null && $place['alone']) {
                $reasons[] = ['counts' => false, 'name' => $name, 'with' => implode(', ', $askers)];
            }
        }

        foreach ($askers as $asker => $name) {
            $place = $places[$asker] ?? null;
            $inTeams = array_filter($candidates, static fn (int|string $id): bool => $places[$id]['inTeam'] ?? false, ARRAY_FILTER_USE_KEY);

            if ($place === null) {
                continue;
            }

            if ($place['together']) {
                $reasons[] = ['counts' => true, 'name' => $name, 'with' => ''];
            } elseif ($place['alone']) {
                // A new pair/team is made on their place and has their solve - one that is there already has its own
                if (count($inTeams) < max(1, count($candidates))) {
                    $reasons[] = ['counts' => true, 'name' => $name, 'with' => ''];
                }

                if ($inTeams !== []) {
                    $reasons[] = ['counts' => false, 'name' => $name, 'with' => implode(', ', $inTeams)];
                }
            }
        }

        return array_values(array_unique($reasons, SORT_REGULAR));
    }
}
