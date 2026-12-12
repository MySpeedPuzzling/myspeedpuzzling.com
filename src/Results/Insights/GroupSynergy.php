<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Insights;

/**
 * One pair or team the player solves with (one puzzling_team = the exact set of people) in the page's filters - its
 * results and how much faster together than the player alone. Its synergy is LineUpSynergy's (the pair/team model).
 */
readonly final class GroupSynergy
{
    /**
     * @param list<GroupResultMember> $partners everybody but the player, in the team's order
     */
    public function __construct(
        public string $teamId,
        public null|string $teamName,
        public int $size,
        public array $partners,
        public int $resultsCount,
        /** Results with a score: no guest, every member with a pace, a rated puzzle, boxed */
        public int $scoredCount,
        /** Median of (your expected solo time ÷ the time together): 1.8 = together 1.8× as fast as you alone; null without your pace */
        public null|float $speedVsAlone,
    ) {
    }
}
