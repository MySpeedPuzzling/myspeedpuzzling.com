<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use SpeedPuzzling\Web\Results\LineUpEstimates;
use SpeedPuzzling\Web\Results\PersonalEstimates;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\LineUp;

/**
 * The estimates of a list page - collections, wishlist, unsolved, marketplace, the Picker's cards
 * (docs/features/pair-team-predictions/README.md D4): the viewer's "Estimates for" decides. Solo → the personal
 * estimates as before (ResolvePersonalEstimates); a line-up (read with the profile row, no statement of its own) → that
 * line-up's estimates INSTEAD of the solo ones - the list still costs one estimate statement, never two. A free
 * player and one who switched predictions off keep the solo behaviour (the lock, nothing).
 */
readonly final class ResolveListEstimates
{
    public function __construct(
        private ResolvePersonalEstimates $resolvePersonalEstimates,
        private ResolveLineUpEstimates $resolveLineUpEstimates,
    ) {
    }

    /**
     * @param array<string> $puzzleIds
     * @param null|LineUp $lineUp A line-up chosen on the page (the Picker's "Who's solving?") instead of the setting
     * @param bool $soloWhenNull The page chose solo explicitly - a null $lineUp is solo, not "follow the setting"
     */
    public function forViewer(null|PlayerProfile $viewer, array $puzzleIds, null|LineUp $lineUp = null, bool $soloWhenNull = false): null|PersonalEstimates|LineUpEstimates
    {
        if ($soloWhenNull === false) {
            $lineUp ??= $viewer?->estimatesLineUp;
        }

        if ($viewer === null || $lineUp === null || $viewer->activeMembership === false || $viewer->timePredictionsOptedOut) {
            return $this->resolvePersonalEstimates->forViewer($viewer, $puzzleIds);
        }

        return $this->resolveLineUpEstimates->forViewer($viewer, $lineUp, $puzzleIds);
    }
}
