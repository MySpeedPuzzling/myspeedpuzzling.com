<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;

/**
 * Who is in a pair/team by the names on somebody's check-in form, not by an organiser's word (docs/features/
 * online-competitions/venue-parts.md §9): whoever came first named them. Such a pair/team stays only until the person
 * themselves says something else - their own word is then a question to a host. Everything else is the organiser's: the list,
 * the participants sheet, a host's yes. Also which people of the event a form made.
 *
 * Read from the check-ins that let somebody in (OnlineCheckInRequest::$cameWith) - one taken back counts no more.
 *
 * @phpstan-import-type CameWith from OnlineCheckInRequest
 */
final readonly class VenueFormPlacements
{
    /**
     * @param array<string, array<string, string>> $placed participant id => pair/team id => who named them (their own name:
     *     they named the others themselves)
     * @param array<string, true> $made participant ids
     * @param array<string, array<string, true>> $byHost participant id => the pairs/teams a host's yes put them into
     */
    private function __construct(
        private array $placed,
        private array $made,
        private array $byHost,
    ) {
    }

    /**
     * @param iterable<array{participantId: string, name: string, cameWith: list<CameWith>}> $checkIns
     */
    public static function from(iterable $checkIns): self
    {
        $placed = [];
        $byHost = [];
        $made = [];

        foreach ($checkIns as $checkIn) {
            foreach ($checkIn['cameWith'] as $cameWith) {
                $people = [...$cameWith['participants'], ['id' => $checkIn['participantId'], 'created' => false, 'by' => $cameWith['by']]];

                foreach ($people as $one) {
                    $id = strtolower($one['id']);
                    $team = strtolower($cameWith['team']);

                    if ($one['created']) {
                        $made[$id] = true;
                    }

                    if ($one['by'] === 'form') {
                        $placed[$id][$team] = $checkIn['name'];
                    } elseif ($one['by'] === 'host') {
                        $byHost[$id][$team] = true;
                    }
                }
            }
        }

        foreach ($byHost as $id => $teams) {
            $placed[$id] = array_diff_key($placed[$id] ?? [], $teams);
        }

        return new self($placed, $made, $byHost);
    }

    /**
     * Whose form put this person and the others of their pair/team together - null: an organiser did. A pair of the list that
     * somebody joined by a form is one too: the organiser's person never heard of them.
     *
     * @param list<string> $mateIds the others in it, participant ids
     */
    public function whoPutTogether(string $participantId, array $mateIds, string $teamId): null|string
    {
        $own = $this->placedBy($participantId, $teamId);

        if ($own !== null || $mateIds === []) {
            return $own;
        }

        $theirs = array_map(fn (string $mateId): null|string => $this->placedBy($mateId, $teamId), $mateIds);

        return in_array(null, $theirs, true) ? null : $theirs[0];
    }

    /**
     * Whose form put this one person into it (their own name: they named the others themselves)
     */
    public function placedBy(string $participantId, string $teamId): null|string
    {
        return $this->placed[strtolower($participantId)][strtolower($teamId)] ?? null;
    }

    public function isByHost(string $participantId, string $teamId): bool
    {
        return isset($this->byHost[strtolower($participantId)][strtolower($teamId)]);
    }

    /**
     * Nobody had them on the list: they are at the event because somebody named them
     */
    public function isMadeByAForm(string $participantId): bool
    {
        return isset($this->made[strtolower($participantId)]);
    }
}
