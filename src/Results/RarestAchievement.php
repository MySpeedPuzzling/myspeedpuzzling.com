<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\BadgeTier;
use SpeedPuzzling\Web\Value\BadgeType;

/**
 * A player's rarest achievement tier, for their row on the Achievement Points board (docs/features/leaderboards.md
 * "Progress boards"): what they hunted, not only how many points it brought
 */
readonly final class RarestAchievement
{
    public function __construct(
        public BadgeType $type,
        public BadgeTier $tier,
        // Share of puzzlers holding this tier, 0-100 (AchievementRarityProvider)
        public float $percent,
    ) {
    }
}
