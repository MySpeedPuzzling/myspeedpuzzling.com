<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupForwardInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupReplay;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\TimePredictionCalculator;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpEstimateBasis;

/**
 * The forward path of the pair/team model v2 (docs/features/puzzle-intelligence/README.md "Pair and team predictions:
 * the forward path", docs/features/pair-team-predictions/README.md step 2): one statement (GroupForwardInputs →
 * GetLineUpEstimateInputs) for any number of line-ups × puzzles, each estimate computed by
 * GroupPredictionModel::predictRow() - the replay's own calculator, so what is shown is what the evaluation measured.
 *
 * - `rough` = the prediction's expected error (the fit's mean |scaled residual| of its kind and scale band × its scale)
 *   above GroupPredictionModel::ROUGH_ERROR - evaluation.md "rough"; an estimate without an expected error (a fit too
 *   thin for one) counts as rough;
 * - `basis`: own_time = a repeat after the line-up's own earlier time on the puzzle; together = the line-up's synergy
 *   rests on its own results (as of the last daily fit); members = none yet (a new line-up, or its first results came
 *   after the last fit);
 * - `resultsTogether` = the line-up's results the model counted at the last daily fit (its experience).
 *
 * The caller passes only line-ups the viewer may see (ViewerLineUps: the viewer's own, or built from visible
 * co-puzzlers, nobody blocked); the statement checks the viewer's membership and the blocks either way again and
 * answers nothing otherwise. Only one number per line-up × puzzle leaves this class - never a member's pace or offset.
 */
readonly final class GroupLineUpEstimateSource implements LineUpEstimateSource
{
    public function __construct(
        private GroupForwardInputs $forwardInputs,
        private ClockInterface $clock,
    ) {
    }

    public function estimatesFor(PlayerProfile $viewer, LineUp $lineUp, array $puzzleIds): array
    {
        $estimates = [];

        foreach ($this->compute($viewer, [$lineUp], array_values(array_unique($puzzleIds))) as [, $estimate]) {
            $estimates[$estimate->puzzleId] = $estimate;
        }

        return $estimates;
    }

    public function estimatesForLineUps(PlayerProfile $viewer, array $lineUps, string $puzzleId): array
    {
        $estimates = [];

        foreach ($this->compute($viewer, $lineUps, [$puzzleId]) as [$position, $estimate]) {
            $estimates[$position] = $estimate;
        }

        return $estimates;
    }

    /**
     * @param list<LineUp> $lineUps
     * @param list<string> $puzzleIds
     * @return list<array{0: int, 1: LineUpEstimate}>
     */
    private function compute(PlayerProfile $viewer, array $lineUps, array $puzzleIds): array
    {
        if ($lineUps === [] || $puzzleIds === []) {
            return [];
        }

        $built = $this->forwardInputs->build($viewer->playerId, $lineUps, $puzzleIds, $this->clock->now());

        if ($built === null) {
            return [];
        }

        [$parameters, $rows] = $built;
        $estimates = [];

        foreach ($rows as ['position' => $position, 'puzzleId' => $puzzleId, 'inputs' => $inputs]) {
            $prediction = GroupPredictionModel::predictRow($parameters, $inputs);
            $window = $prediction->window;

            if ($window === null) {
                continue;
            }

            $basis = match (true) {
                $prediction->kind === GroupReplay::KIND_OWN => LineUpEstimateBasis::OwnTime,
                $inputs->experience > 0 => LineUpEstimateBasis::Together,
                default => LineUpEstimateBasis::Members,
            };

            $estimates[] = [$position, new LineUpEstimate(
                puzzleId: $puzzleId,
                predictedSeconds: TimePredictionCalculator::seconds(exp($prediction->centre)),
                range50Low: TimePredictionCalculator::seconds(exp($window[1])),
                range50High: TimePredictionCalculator::seconds(exp($window[2])),
                range80Low: TimePredictionCalculator::seconds(exp($window[0])),
                range80High: TimePredictionCalculator::seconds(exp($window[3])),
                rough: $prediction->rough !== false,
                basis: $basis,
                resultsTogether: $inputs->experience,
            )];
        }

        return $estimates;
    }
}
