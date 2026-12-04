<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What a league roster lands in (GetLeagueRosterTargets): the league's divisions and sides, its events with the rounds
 * of its weeks, and its teams by ticket. `stateHash` covers the teams and tickets - the confirm is refused when they
 * changed since the preview.
 */
readonly final class LeagueRosterTargets
{
    /**
     * @param list<array{id: string, name: string}> $divisions
     * @param list<array{id: string, name: string}> $sides
     * @param list<LeagueRosterEvent> $events
     * @param array<string, array{entrantId: string, name: string, removed: bool, divisionId: null|string, sideId: null|string}> $teamsByTicket ticket key => its team
     * @param array<string, string> $eventOfTicket ticket key => the league event a participant holds it in
     * @param array<string, list<string>> $placesOfTicket ticket key => the places of the nights it is entered in there
     * @param array<string, list<string>> $roundsOfTicket ticket key => the league rounds its participant is entered in
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public RoundCategory $category,
        public array $divisions,
        public array $sides,
        public array $events,
        public array $teamsByTicket,
        public array $eventOfTicket,
        /** The league's teams, removed ones included - what League::MAX_ENTRANTS counts */
        public int $teamCount,
        public string $stateHash,
        public array $placesOfTicket = [],
        public array $roundsOfTicket = [],
    ) {
    }

    /**
     * Where a team can play: an event, or each place of an event holding several - `id` is what a choice names
     * (the event's id, or "<event id>|<place>")
     *
     * @return list<array{id: string, name: string, eventId: string, place: null|string, sideId: null|string}>
     */
    public function venues(): array
    {
        $venues = [];

        foreach ($this->events as $event) {
            $places = $event->places();

            if ($places === []) {
                $venues[] = ['id' => $event->id, 'name' => $event->name, 'eventId' => $event->id, 'place' => null, 'sideId' => $event->sideOf(null)];

                continue;
            }

            foreach ($places as $place) {
                $venues[] = [
                    'id' => self::venueKey($event->id, $place),
                    'name' => $event->name . ' – ' . $place,
                    'eventId' => $event->id,
                    'place' => $place,
                    'sideId' => $event->sideOf($place),
                ];
            }
        }

        return $venues;
    }

    /**
     * The venue a choice names (case-insensitive - choices are kept lower-cased), or null when the league has none such
     *
     * @return null|array{id: string, name: string, eventId: string, place: null|string, sideId: null|string}
     */
    public function venue(string $key): null|array
    {
        foreach ($this->venues() as $venue) {
            if (mb_strtolower($venue['id']) === mb_strtolower(trim($key))) {
                return $venue;
            }
        }

        return null;
    }

    public static function venueKey(string $eventId, null|string $place): string
    {
        return $place === null ? $eventId : $eventId . '|' . LeagueRosterEvent::placeKey($place);
    }

    public function venueName(null|string $eventId, null|string $place): null|string
    {
        return $eventId === null ? null : $this->venue(self::venueKey($eventId, $place))['name'] ?? $this->event($eventId)?->name;
    }

    public function event(string $competitionId): null|LeagueRosterEvent
    {
        foreach ($this->events as $event) {
            if ($event->id === $competitionId) {
                return $event;
            }
        }

        return null;
    }

    public function hasDivision(string $divisionId): bool
    {
        return in_array($divisionId, array_column($this->divisions, 'id'), true);
    }

    public function hasSide(string $sideId): bool
    {
        return in_array($sideId, array_column($this->sides, 'id'), true);
    }

    public function divisionName(null|string $divisionId): null|string
    {
        foreach ($this->divisions as $division) {
            if ($division['id'] === $divisionId) {
                return $division['name'];
            }
        }

        return null;
    }

    public function sideName(null|string $sideId): null|string
    {
        foreach ($this->sides as $side) {
            if ($side['id'] === $sideId) {
                return $side['name'];
            }
        }

        return null;
    }
}
