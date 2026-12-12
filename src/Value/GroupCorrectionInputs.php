<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What model v3's correction (GroupCorrection) reads of one pair/team result - every value as of the result: only what
 * was there strictly before it by the as-of tuple (COALESCE(finished_at, tracked_at), tracked_at). Built by
 * Group\GroupPredictionModel::correctionInputs() from the GroupResultSet and v2's own sequential residuals.
 */
readonly final class GroupCorrectionInputs
{
    public function __construct(
        // People in the pair/team, guests included
        public int $members,
        // Members without a player account
        public int $guests,
        // Everybody's first try (the result's flag)
        public bool $first,
        public bool $competition,
        // The puzzle's difficulty indices before the result
        public int $k,
        // The picture estimate's log difficulty (null = none / a secret puzzle)
        public null|float $imageLog,
        // The log difficulty v2 used
        public float $logDifficulty,
        public int $pieces,
        // Solo results before this one: the fewest and the most of a registered member, and how many members had none
        public int $soloMin,
        public int $soloMax,
        public int $soloNone,
        // The pair's/team's earlier v2 residuals, faded and shrunk (GroupCorrection::TEAM_HALF_LIFE_DAYS, TEAM_PSEUDO_WEIGHT)
        public float $teamResidual,
        // The pair's/team's predictable results before this one
        public int $experience,
        // Days since its previous predictable result (null = none)
        public null|float $daysSinceTeam,
        // The puzzle's brand (null = none)
        public null|string $brandId,
    ) {
    }

    /**
     * The size class of the brand offsets and the interactions: 2, 3, 4 (= four or more)
     */
    public function sizeClass(): int
    {
        return min(4, max(2, $this->members));
    }
}
