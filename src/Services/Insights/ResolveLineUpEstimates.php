<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use SpeedPuzzling\Web\Results\LineUpEstimate;
use SpeedPuzzling\Web\Results\LineUpEstimates;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\LineUp;

/**
 * Who sees pair/team time estimates and the one call every surface makes (docs/features/pair-team-predictions/README.md,
 * "Contract between the forward path and the UI") - ResolvePersonalEstimates' rules for a line-up:
 * - null for a guest: nothing shown, nothing queried;
 * - locked for a viewer without an active membership (a free trial counts) - nothing queried;
 * - opted out for a viewer who switched time predictions off - nothing queried (D8: a partner's switch is about what
 *   that partner sees, not the viewer);
 * - else LineUpEstimateSource: one statement for the whole list.
 *
 * The line-up is always one the viewer belongs to or built from people they may see (ViewerLineUps, the "Estimates
 * for" setting on the profile row) - never a team id taken from a request as it came.
 */
readonly final class ResolveLineUpEstimates
{
    public function __construct(
        private LineUpEstimateSource $source,
    ) {
    }

    /**
     * @param array<string> $puzzleIds the puzzles on the page (duplicates are fine)
     */
    public function forViewer(null|PlayerProfile $viewer, LineUp $lineUp, array $puzzleIds): null|LineUpEstimates
    {
        if ($viewer === null) {
            return null;
        }

        if ($viewer->activeMembership === false) {
            return LineUpEstimates::locked();
        }

        if ($viewer->timePredictionsOptedOut) {
            return LineUpEstimates::optedOut();
        }

        $puzzleIds = array_values(array_unique($puzzleIds));

        return LineUpEstimates::shown($lineUp, $puzzleIds === [] ? [] : $this->source->estimatesFor($viewer, $lineUp, $puzzleIds));
    }

    /**
     * One puzzle for several line-ups - the choosers' rows. One statement PER LINE-UP (the contract asks the source for
     * one line-up × many puzzles); the choosers cap their rows (LineUpChooser::MAX_ROWS). Step 2 may add a
     * many-line-ups × one-puzzle statement and swap it in here.
     *
     * @param list<LineUp> $lineUps
     *
     * @return array<int, null|LineUpEstimate> by the line-up's index in $lineUps; empty for a viewer who sees no times
     */
    public function forLineUps(null|PlayerProfile $viewer, array $lineUps, string $puzzleId): array
    {
        if ($viewer === null || $viewer->activeMembership === false || $viewer->timePredictionsOptedOut) {
            return [];
        }

        $estimates = [];

        foreach ($lineUps as $index => $lineUp) {
            $estimates[$index] = $this->source->estimatesFor($viewer, $lineUp, [$puzzleId])[$puzzleId] ?? null;
        }

        return $estimates;
    }
}
