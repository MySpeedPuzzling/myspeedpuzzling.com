<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLocks;
use SpeedPuzzling\Web\Value\CompetitionParticipantsLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;
use SpeedPuzzling\Web\Value\League\LeagueWizardRoundPuzzles;

/**
 * The league wizard's "Which puzzle each night?" (creation-wizard.md "A league", J15) in one transaction: a new puzzle
 * is added once, to the first night that has it (AddPuzzleToCompetitionRound); then every night's puzzles become its
 * list (SetCompetitionRoundPuzzles) and its format follows (EditCompetitionRound: a pool = pick 1 - each team solves one
 * puzzle of it; one puzzle = one result). Holds the league's key and every event's participants lock its nested
 * EditCompetitionRound takes (league → events, the one lock order). Sent again it changes nothing: the lists are set,
 * never appended. An orchestration of existing messages.
 */
readonly final class SetUpLeagueWizardPuzzles implements SerializedByLocks
{
    /**
     * @param array<string, AddPuzzleToCompetitionRound> $newPuzzles by key
     * @param list<LeagueWizardRoundPuzzles> $rounds
     */
    public function __construct(
        public string $leagueId,
        public array $newPuzzles,
        public array $rounds,
    ) {
        $roundIds = [];

        foreach ($rounds as $round) {
            $roundIds[$round->roundId] = true;

            foreach ($round->newPuzzleKeys as $key) {
                if (isset($newPuzzles[$key]) === false) {
                    throw new \InvalidArgumentException('A new puzzle of a night is one of the new puzzles.');
                }
            }
        }

        foreach ($newPuzzles as $newPuzzle) {
            if (isset($roundIds[$newPuzzle->roundId]) === false) {
                throw new \InvalidArgumentException('A new puzzle is added to a night set up here.');
            }
        }
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }

    public function moreLockKeys(): array
    {
        return array_values(array_unique(array_map(
            static fn (LeagueWizardRoundPuzzles $round): string => CompetitionParticipantsLock::key($round->competitionId),
            $this->rounds,
        )));
    }
}
