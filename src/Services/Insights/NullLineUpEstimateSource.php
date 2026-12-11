<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\LineUp;

/**
 * The stand-in until the forward path of model v2 exists (docs/features/pair-team-predictions/README.md step 2):
 * no estimates, no statement - the surfaces show their "no estimate together yet" state. Step 2 wires its own
 * LineUpEstimateSource in config/services.php.
 */
readonly final class NullLineUpEstimateSource implements LineUpEstimateSource
{
    public function estimatesFor(PlayerProfile $viewer, LineUp $lineUp, array $puzzleIds): array
    {
        return [];
    }
}
