<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Query\GetLeaguePuzzlePlanRows;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;

/**
 * The puzzle plan where results are entered (docs/features/leagues/puzzle-plan.md "On the night"): which of the round's
 * puzzles is planned for each entry, so the live entry, the results desk and the participants sheet start from it. Only
 * a suggestion - what is recorded is what the person saves, and the result's write path knows nothing of the plan.
 *
 * For those who may enter the round's results; it names round puzzles by id, as their own state does - never a puzzle,
 * so a secret one stays secret. A round nobody planned costs one statement.
 */
readonly final class PlannedRoundPuzzles
{
    public function __construct(
        private GetLeaguePuzzlePlanRows $getLeaguePuzzlePlanRows,
        private GetLeagueParticipantEntrants $getLeagueParticipantEntrants,
    ) {
    }

    /**
     * @param list<string> $roundIds rounds where each entry solves one puzzle - any other is left out
     * @return array<string, array<string, string>> round id => entry ref => round puzzle id
     */
    public function ofRounds(array $roundIds): array
    {
        /** @var array<string, array<string, array{teams: array<string, string>, divisionIds: list<string>}>> $plans league id => round id */
        $plans = [];

        foreach ($this->getLeaguePuzzlePlanRows->plannedInRounds($roundIds) as $planned) {
            $plans[$planned['leagueId']][$planned['roundId']]['teams'][$planned['entrantId']] = $planned['roundPuzzleId'];
            $plans[$planned['leagueId']][$planned['roundId']]['divisionIds'] = $planned['divisionIds'];
        }

        if ($plans === []) {
            return [];
        }

        $entries = $this->getLeaguePuzzlePlanRows->entriesOfRounds(array_values(array_unique(array_map(strval(...), array_merge(...array_map(array_keys(...), array_values($plans)))))));
        $puzzles = [];

        foreach ($plans as $leagueId => $rounds) {
            ['identity' => $identity, 'teams' => $teams] = $this->getLeagueParticipantEntrants->read((string) $leagueId);

            foreach ($rounds as $roundId => $plan) {
                foreach ($entries[$roundId] ?? [] as $entry) {
                    $resolution = $identity->resolve($entry['ref'], $entry['participantIds'], $plan['divisionIds'] !== [] ? $plan['divisionIds'] : [null]);

                    if ($resolution->outcome === LeagueEntryResolution::TEAM && $resolution->entrantId !== null && ($teams[$resolution->entrantId]['removed'] ?? true) === false && isset($plan['teams'][$resolution->entrantId])) {
                        $puzzles[(string) $roundId][$entry['ref']] ??= $plan['teams'][$resolution->entrantId];
                    }
                }
            }
        }

        return $puzzles;
    }

    /**
     * @return array<string, string> entry ref => round puzzle id; [] without a plan, or where everybody solves every puzzle
     */
    public function ofRound(string $roundId, string $puzzleFormat, null|int $puzzlesToSolve): array
    {
        return $puzzleFormat === 'pick' && $puzzlesToSolve === 1 ? $this->ofRounds([$roundId])[strtolower($roundId)] ?? [] : [];
    }
}
