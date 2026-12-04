<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

/**
 * An event (a venue) with rounds in a league's weeks, and those rounds.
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
    public function roundsOf(null|string $divisionId, null|int $weekday = null): array
    {
        $rounds = array_values(array_filter(
            $this->rounds,
            static fn (LeagueRosterRound $round): bool => $round->makeUp === false && $round->divisionId === $divisionId,
        ));

        if ($weekday !== null) {
            $onTheDay = array_values(array_filter($rounds, static fn (LeagueRosterRound $round): bool => $round->weekday === $weekday));

            if ($onTheDay !== []) {
                $rounds = $onTheDay;
            }
        }

        return array_values(array_unique(array_map(static fn (LeagueRosterRound $round): string => $round->id, $rounds)));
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
    public function playsOn(null|string $divisionId, int $weekday): bool
    {
        foreach ($this->rounds as $round) {
            if ($round->makeUp === false && $round->divisionId === $divisionId && $round->weekday === $weekday) {
                return true;
            }
        }

        return false;
    }
}
