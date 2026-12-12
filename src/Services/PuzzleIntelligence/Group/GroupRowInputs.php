<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence\Group;

/**
 * Everything one pair/team prediction needs, as of its moment - the input of GroupPredictionModel::predictRow(), the one
 * calculator of the replay (a stored result as of its solve, built from the GroupResultSet and the running state) and
 * of the forward path (a line-up × a puzzle now, built from live tables and the state the daily job stored -
 * GroupForwardState, docs/features/puzzle-intelligence/README.md "Pair and team predictions: the forward path").
 *
 * The pair's/team's synergy and the puzzle's "splits well" offset come as SUMS, not finished effects: the calculator
 * fades them to $at with the fit's half-life and shrinks them with the fit's κ - so a state stored days ago gives
 * exactly what the replay gives at the same moment.
 */
readonly final class GroupRowInputs
{
    /**
     * @param list<array{0: int, 1: float, 2: int, 3: float}> $memberStates per registered member (guests have none): results
     *                                                                     and residual sum over all their pairs/teams, then
     *                                                                     over their all-known ones - before this one
     */
    public function __construct(
        // When the prediction is for (epoch seconds) - the fading of the sums
        public float $at,
        // People in the pair/team, guests included
        public int $members,
        // Members without a pace at the piece count before the moment (guests included)
        public int $unknown,
        // Σ 1 / (paceᵢ × e^driftᵢ) and Σ 1 / paceᵢ of the known members (GroupResultSetLoader::rates())
        public float $rate,
        public float $rateWithoutDrift,
        // Everybody's first try (a stored result: its flag; forward: no registered member has a time of the puzzle)
        public bool $first,
        // Members who had solved the puzzle before (H2, killed - kept for its switch)
        public int $knowers,
        // At an event (forward: never)
        public bool $competition,
        // The puzzle's difficulty indices before the moment and its picture estimate (none for a secret puzzle)
        public int $k,
        public float $sumLog,
        public null|float $score,
        public null|float $imageLog,
        // The pair's/team's predictable results before this one, its faded weight and weighted residual sum as of its last
        // one ($teamLast)
        public int $experience,
        public float $teamWeights,
        public float $teamSum,
        public float $teamLast,
        public array $memberStates,
        // The pair's/team's latest earlier time on the puzzle (log seconds) - a repeat after it; null = none / a first try
        public null|float $ownEarlier,
        // H3: the puzzle's "splits well" weight and sum as of $puzzleLast
        public float $puzzleWeight,
        public float $puzzleSum,
        public float $puzzleLast,
    ) {
    }

    /**
     * The same inputs for a result at an event - the forward path never is; a result added at one gets the model's event
     * offset like the replay gives it (GroupShownPredictor, the solo freeze's SolveConditions::competition)
     */
    public function atEvent(): self
    {
        return new self(
            at: $this->at,
            members: $this->members,
            unknown: $this->unknown,
            rate: $this->rate,
            rateWithoutDrift: $this->rateWithoutDrift,
            first: $this->first,
            knowers: $this->knowers,
            competition: true,
            k: $this->k,
            sumLog: $this->sumLog,
            score: $this->score,
            imageLog: $this->imageLog,
            experience: $this->experience,
            teamWeights: $this->teamWeights,
            teamSum: $this->teamSum,
            teamLast: $this->teamLast,
            memberStates: $this->memberStates,
            ownEarlier: $this->ownEarlier,
            puzzleWeight: $this->puzzleWeight,
            puzzleSum: $this->puzzleSum,
            puzzleLast: $this->puzzleLast,
        );
    }
}
