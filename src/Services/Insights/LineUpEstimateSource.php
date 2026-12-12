<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\LineUp;

/**
 * Where pair/team estimates come from - the forward path of model v2 (docs/features/pair-team-predictions/README.md,
 * "Architecture" step 2, "Contract between the forward path and the UI"): "this line-up, these puzzles, now".
 *
 * ONE statement per call, however many puzzles; fails closed (no fit, no pace, a secret puzzle → the puzzle is
 * missing from the answer). The viewer's membership and opt-out are checked before (ResolveLineUpEstimates) - an
 * implementation only computes.
 *
 * The forward path is GroupLineUpEstimateSource (GetLineUpEstimateInputs + GroupPredictionModel::predictRow());
 * NullLineUpEstimateSource answers nothing - every surface then shows its "no estimate together yet" state.
 */
interface LineUpEstimateSource
{
    /**
     * @param list<string> $puzzleIds unique
     *
     * @return array<string, LineUpEstimate> keyed by puzzle id
     */
    public function estimatesFor(PlayerProfile $viewer, LineUp $lineUp, array $puzzleIds): array;

    /**
     * One puzzle for several line-ups - the chooser's and the sheet's rows - in ONE statement, however many line-ups.
     *
     * @param list<LineUp> $lineUps
     *
     * @return array<int, LineUpEstimate> by the line-up's index in $lineUps; a line-up without an estimate is missing
     */
    public function estimatesForLineUps(PlayerProfile $viewer, array $lineUps, string $puzzleId): array;
}
