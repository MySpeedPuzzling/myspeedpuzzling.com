<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupForwardInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupReplay;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupRowInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupRowPrediction;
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
 *   thin for one) counts as rough, and so does one of a puzzle without any difficulty (the gate verdict - GroupRowPrediction::shownAsRough());
 * - `basis`: own_time = a repeat after the line-up's own earlier time on the puzzle; together = the line-up's synergy
 *   rests on its own results (as of the last daily fit); members = none yet (a new line-up, or its first results came
 *   after the last fit);
 * - `resultsTogether` = the line-up's own "N together" (LineUp::$resultsTogether - Query\ResultsTogether), the number
 *   the chooser and the add form print; the model's count at the last daily fit (its experience) only decides the
 *   basis and never leaves this class.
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
            $estimate = self::estimateOf($puzzleId, GroupPredictionModel::predictRow($parameters, $inputs), $inputs, $lineUps[$position]->resultsTogether ?? 0);

            if ($estimate !== null) {
                $estimates[] = [$position, $estimate];
            }
        }

        return $estimates;
    }

    /**
     * One prediction as the estimate that is shown - shared with the frozen prediction written on add
     * (GroupShownPredictor), so the puzzle page and the result page can never tell two stories. Null = the fit cannot
     * give a window. `$resultsTogether` = the line-up's printed "N together" (Query\ResultsTogether), never the model's
     * experience.
     */
    public static function estimateOf(string $puzzleId, GroupRowPrediction $prediction, GroupRowInputs $inputs, int $resultsTogether): null|LineUpEstimate
    {
        $window = $prediction->window;

        if ($window === null) {
            return null;
        }

        return new LineUpEstimate(
            puzzleId: $puzzleId,
            predictedSeconds: TimePredictionCalculator::seconds(exp($prediction->centre)),
            range50Low: TimePredictionCalculator::seconds(exp($window[1])),
            range50High: TimePredictionCalculator::seconds(exp($window[2])),
            range80Low: TimePredictionCalculator::seconds(exp($window[0])),
            range80High: TimePredictionCalculator::seconds(exp($window[3])),
            rough: $prediction->shownAsRough(),
            basis: self::basisOf($prediction, $inputs),
            resultsTogether: $resultsTogether,
            roughByPuzzle: $prediction->shownAsRough() && GroupRowPrediction::bucketIsRoughByPuzzle($prediction->bucket),
        );
    }

    public static function basisOf(GroupRowPrediction $prediction, GroupRowInputs $inputs): LineUpEstimateBasis
    {
        return match (true) {
            $prediction->kind === GroupReplay::KIND_OWN => LineUpEstimateBasis::OwnTime,
            $inputs->experience > 0 => LineUpEstimateBasis::Together,
            default => LineUpEstimateBasis::Members,
        };
    }
}
