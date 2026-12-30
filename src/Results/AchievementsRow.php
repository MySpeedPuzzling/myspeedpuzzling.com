<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * "Achievements" among the rows of a profile (Services\Xp\AchievementsOfProfile)
 */
readonly final class AchievementsRow
{
    /**
     * @param list<BadgeResult> $medals the best few, as they stand in the row
     */
    public function __construct(
        public array $medals = [],
        /** Earned ones, counted like the achievements page; what the owner has not revealed yet is among them */
        public int $earned = 0,
        /** How many there are for this player, counted like the achievements page */
        public int $total = 0,
        /** The owner's new ones waiting for the reveal */
        public int $toReveal = 0,
        /** The owner has earned some, and only members see them */
        public bool $forMembers = false,
    ) {
    }
}
