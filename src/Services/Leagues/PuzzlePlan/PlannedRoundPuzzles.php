<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Query\GetLeaguePuzzlePlanRows;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;

/**
 * The puzzle plan where results are entered (docs/features/leagues/puzzle-plan.md "On the night"): which of the round's
 * puzzles is planned for each entry - on a make-up night the one the team missed (MissedNightPuzzles) - so the live
 * entry, the results desk and the participants sheet start from it. Only a suggestion - what is recorded is what the
 * person saves, and the result's write path knows nothing of the plan.
 *
 * For those who may enter the round's results; it names the round's own puzzles by id, as their state does - never a
 * puzzle or another night, so a secret one stays secret. A round nobody planned costs one statement.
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
        ['planned' => $plannedPlaces, 'makeUps' => $makeUps] = $this->getLeaguePuzzlePlanRows->plannedInRounds($roundIds);
        /** @var array<string, array<string, array{teams: array<string, string>, divisionIds: list<string>}>> $plans league id => round id */
        $plans = [];
        /** @var array<string, true> $nights every night whose entries are needed */
        $nights = [];

        foreach ($plannedPlaces as $planned) {
            $plans[$planned['leagueId']][$planned['roundId']]['teams'][$planned['entrantId']] = $planned['roundPuzzleId'];
            $plans[$planned['leagueId']][$planned['roundId']]['divisionIds'] = $planned['divisionIds'];
            $nights[$planned['roundId']] = true;
        }

        $seasons = [];

        foreach ($makeUps as $leagueId => $makeUpRoundIds) {
            $seasons[$leagueId] = $this->getLeaguePuzzlePlanRows->makeUpNights((string) $leagueId, $makeUpRoundIds);

            foreach ($seasons[$leagueId]['nights'] as $night) {
                $nights[$night['roundId']] = true;
            }
        }

        if ($nights === []) {
            return [];
        }

        $entries = $this->getLeaguePuzzlePlanRows->entriesOfRounds(array_map(strval(...), array_keys($nights)));
        $puzzles = [];

        foreach (array_keys($plans + $seasons) as $leagueId) {
            ['identity' => $identity, 'teams' => $teams] = $this->getLeagueParticipantEntrants->read((string) $leagueId);

            foreach ($plans[$leagueId] ?? [] as $roundId => $plan) {
                foreach ($entries[$roundId] ?? [] as $entry) {
                    $resolution = $identity->resolve($entry['ref'], $entry['participantIds'], $plan['divisionIds'] !== [] ? $plan['divisionIds'] : [null]);

                    if ($resolution->outcome === LeagueEntryResolution::TEAM && $resolution->entrantId !== null && ($teams[$resolution->entrantId]['removed'] ?? true) === false && isset($plan['teams'][$resolution->entrantId])) {
                        $puzzles[(string) $roundId][$entry['ref']] ??= $plan['teams'][$resolution->entrantId];
                    }
                }
            }

            if (isset($seasons[$leagueId])) {
                $missed = new MissedNightPuzzles($seasons[$leagueId], $entries, $identity, $teams);

                foreach ($makeUps[$leagueId] ?? [] as $roundId) {
                    foreach ($missed->ofMakeUpNight($roundId) as $ref => $roundPuzzleId) {
                        $puzzles[$roundId][$ref] ??= $roundPuzzleId;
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
