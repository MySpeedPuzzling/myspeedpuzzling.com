<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetDuplicateCandidates;
use SpeedPuzzling\Web\Query\GetPuzzleMergeOverlap;
use SpeedPuzzling\Web\Results\PuzzleMergeOverlapPerson;
use SpeedPuzzling\Web\Results\PuzzleMergeOverlapTime;
use SpeedPuzzling\Web\Services\DuplicateResults\DuplicateClassifier;
use SpeedPuzzling\Web\Value\DuplicateTier;

/**
 * What a merge will do with the people who have results on more than one of its puzzles - shown on the merge review
 * before anybody approves (docs/features/puzzle-approvals.md "Who has results on more than one").
 *
 * Nothing here decides anything: the merge moves every result, and what follows is the existing machinery, predicted
 * with its own code - the same time twice is judged by the duplicate detection's query and classifier as if the
 * puzzles were one (GetDuplicateCandidates::acrossPuzzles + DuplicateClassifier), first tries on two of the puzzles
 * become a first-try conflict on "Review your results". The player decides both; no reviewer merges results.
 */
readonly final class PuzzleMergeOverlap
{
    public function __construct(
        private GetPuzzleMergeOverlap $getPuzzleMergeOverlap,
        private GetDuplicateCandidates $getDuplicateCandidates,
        private DuplicateClassifier $duplicateClassifier,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @return list<PuzzleMergeOverlapPerson>
     */
    public function of(array $puzzleIds): array
    {
        $rows = $this->getPuzzleMergeOverlap->ofPuzzles($puzzleIds);

        if ($rows === []) {
            return [];
        }

        /** @var array<string, array{name: null|string, code: string, masked: bool, times: array<string, PuzzleMergeOverlapTime>}> $people */
        $people = [];

        foreach ($rows as $row) {
            $people[$row['playerId']] ??= ['name' => $row['name'], 'code' => $row['code'], 'masked' => $row['masked'], 'times' => []];
            $people[$row['playerId']]['times'][$row['time']->timeId] = $row['time'];
        }

        /** @var array<string, list<array{older: PuzzleMergeOverlapTime, newer: PuzzleMergeOverlapTime, tier: DuplicateTier}>> $duplicates */
        $duplicates = [];

        foreach ($this->getDuplicateCandidates->acrossPuzzles($puzzleIds) as $candidate) {
            $times = $people[$candidate->personId]['times'] ?? [];
            $older = $times[$candidate->older->timeId] ?? null;
            $newer = $times[$candidate->newer->timeId] ?? null;
            $classification = $this->duplicateClassifier->classify($candidate);

            if ($older !== null && $newer !== null && $classification !== null) {
                $duplicates[$candidate->personId][] = ['older' => $older, 'newer' => $newer, 'tier' => $classification->tier];
            }
        }

        $overlap = [];

        foreach ($people as $playerId => $person) {
            $timesByPuzzle = [];
            $firstTryPuzzles = [];

            // The reported puzzles' order, each person's results oldest first (the query's order)
            foreach ($puzzleIds as $puzzleId) {
                foreach ($person['times'] as $time) {
                    if ($time->puzzleId === $puzzleId) {
                        $timesByPuzzle[$puzzleId][] = $time;

                        if ($time->firstAttempt) {
                            $firstTryPuzzles[$puzzleId] = true;
                        }
                    }
                }
            }

            $overlap[] = new PuzzleMergeOverlapPerson(
                playerId: (string) $playerId,
                name: $person['name'],
                code: $person['code'],
                masked: $person['masked'],
                timesByPuzzle: $timesByPuzzle,
                duplicates: $duplicates[$playerId] ?? [],
                // One first try per person per puzzle - first tries on two of the puzzles become two on one
                firstTryConflict: count($firstTryPuzzles) > 1,
            );
        }

        return $overlap;
    }
}
