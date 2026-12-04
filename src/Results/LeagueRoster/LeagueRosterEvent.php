<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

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
            $onTheDay = array_values(array_filter($rounds, static fn (LeagueRosterRound $round): bool => $round->weekday === $weekday));

            if ($onTheDay !== []) {
                $rounds = $onTheDay;
            }
        }

        return array_values(array_unique(array_map(static fn (LeagueRosterRound $round): string => $round->id, $rounds)));
    }

    /**
     * Its places in the order of their first night (null = nights without a place) - [] when the event is the place
     *
     * @return list<null|string>
     */
    public function places(): array
    {
        $places = [];

        foreach ($this->rounds as $round) {
            $places[self::placeKey($round->place)] ??= $round->place;
        }

        return array_values($places) === [null] ? [] : array_values($places);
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
     * Does the event hold that place (null: its nights without a place, or the event is the place)?
     */
    public function hasPlace(null|string $place): bool
    {
        $places = $this->places();

        if ($places === []) {
            return $place === null;
        }

        foreach ($places as $candidate) {
            if (self::placeKey($candidate) === self::placeKey($place)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Places are told apart case-insensitively (a chosen venue key is stored lower-cased)
     */
    public static function placeKey(null|string $place): string
    {
        return $place === null ? '' : strtolower(trim($place));
    }

    private function atPlace(LeagueRosterRound $round, null|string $place): bool
    {
        return $this->places() === [] || self::placeKey($round->place) === self::placeKey($place);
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
