<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

use SpeedPuzzling\Web\Value\League\LeaguePlaceName;

/**
 * An event with rounds in a league's weeks, and those rounds. An event holding several places (J16: the league wizard's
 * places competing as sides, or the weeks page) is one venue per place - a team plays only its own place's nights.
 */
readonly final class LeagueRosterEvent
{
    /**
     * @param list<LeagueRosterRound> $rounds by start
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $rounds,
    ) {
    }

    /**
     * The regular rounds a team of the division plays here (make-ups are added by hand) - on one weekday when given.
     *
     * @return list<string>
     */
    public function roundsOf(null|string $divisionId, null|int $weekday = null, null|string $place = null): array
    {
        $rounds = array_values(array_filter(
            $this->rounds,
            fn (LeagueRosterRound $round): bool => $round->makeUp === false && $round->divisionId === $divisionId && $this->atPlace($round, $place),
        ));

        if ($weekday !== null) {
            // A night whose day is not known yet may be on that day too
            $onTheDay = array_values(array_filter($rounds, static fn (LeagueRosterRound $round): bool => $round->weekday === null || $round->weekday === $weekday));

            if ($onTheDay !== []) {
                $rounds = $onTheDay;
            }
        }

        return array_values(array_unique(array_map(static fn (LeagueRosterRound $round): string => $round->id, $rounds)));
    }

    /**
     * Its places in the order of their first regular night - [] when the event is the place. Make-ups never make a place,
     * and a regular night without a place belongs to none (the organiser page warns about it), never to an extra venue.
     *
     * @return list<string>
     */
    public function places(): array
    {
        $places = [];

        foreach ($this->rounds as $round) {
            if ($round->makeUp === false && $round->place !== null) {
                $places[self::placeKey($round->place)] ??= $round->place;
            }
        }

        return array_values($places);
    }

    /**
     * The side most of the place's nights are played for (null: none set)
     */
    public function sideOf(null|string $place): null|string
    {
        $count = [];

        foreach ($this->rounds as $round) {
            if ($round->sideId !== null && self::placeKey($round->place) === self::placeKey($place)) {
                $count[$round->sideId] = ($count[$round->sideId] ?? 0) + 1;
            }
        }

        arsort($count);

        return array_key_first($count);
    }

    /**
     * Places are told apart as LeaguePlaceName compares them (a chosen venue key is stored lower-cased)
     */
    public static function placeKey(null|string $place): string
    {
        return LeaguePlaceName::key($place);
    }

    private function atPlace(LeagueRosterRound $round, null|string $place): bool
    {
        return $this->places() === [] || ($place !== null && $round->place !== null && self::placeKey($round->place) === self::placeKey($place));
    }

    public function hasRound(string $roundId): bool
    {
        foreach ($this->rounds as $round) {
            if ($round->id === $roundId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does any of its regular rounds of the division fall on the weekday?
     */
    public function playsOn(null|string $divisionId, int $weekday, null|string $place = null): bool
    {
        foreach ($this->rounds as $round) {
            if ($round->makeUp === false && $round->divisionId === $divisionId && $round->weekday === $weekday && $this->atPlace($round, $place)) {
                return true;
            }
        }

        return false;
    }
}
