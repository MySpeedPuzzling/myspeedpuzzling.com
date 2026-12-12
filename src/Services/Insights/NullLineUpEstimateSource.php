<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Insights;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\LineUp;

/**
 * No estimates, no statement - every surface shows its "no estimate together yet" state. Not wired: the forward path
 * (GroupLineUpEstimateSource) is the source in config/services.php; this one is for switching pair/team estimates off
 * by pointing the alias at it.
 */
readonly final class NullLineUpEstimateSource implements LineUpEstimateSource
{
    public function estimatesFor(PlayerProfile $viewer, LineUp $lineUp, array $puzzleIds): array
    {
        return [];
    }

    public function estimatesForLineUps(PlayerProfile $viewer, array $lineUps, string $puzzleId): array
    {
        return [];
    }
}
