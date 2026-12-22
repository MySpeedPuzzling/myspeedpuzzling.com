<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * The rounds a player may enter and publish results of as a manager of their league (GetLeagueManagerRounds). Ids are
 * lower-cased.
 */
readonly final class LeagueManagerRounds
{
    /**
     * @param array<string, array<string, string>> $rounds league id => round id => the round's event
     */
    public function __construct(
        private array $rounds = [],
    ) {
    }

    /**
     * The round is in a league the player manages - in this one, when `$leagueId` is given
     */
    public function hasRound(string $roundId, null|string $leagueId = null): bool
    {
        $roundId = strtolower($roundId);

        return $leagueId !== null
            ? isset($this->rounds[strtolower($leagueId)][$roundId])
            : array_any($this->rounds, static fn (array $rounds): bool => isset($rounds[$roundId]));
    }

    /**
     * The event has a round in this league that the player manages results of
     */
    public function hasEvent(string $competitionId, string $leagueId): bool
    {
        return in_array(strtolower($competitionId), $this->rounds[strtolower($leagueId)] ?? [], true);
    }

    /**
     * The event's rounds the player manages results of, whichever of their leagues each is in
     *
     * @return list<string>
     */
    public function roundsOfEvent(string $competitionId): array
    {
        $competitionId = strtolower($competitionId);
        $ofEvent = [];

        foreach ($this->rounds as $rounds) {
            $ofEvent += array_filter($rounds, static fn (string $ofCompetition): bool => $ofCompetition === $competitionId);
        }

        return array_map(strval(...), array_keys($ofEvent));
    }
}
