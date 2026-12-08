<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Value\Puzzled\RankDistribution;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * A player's "Puzzled" personality (docs/features/puzzled-2026.md, PLAN §4): each of the nine habit ratios is ranked
 * against the community (percent_rank over every player with 5+ solves of the year), the habit ranking highest wins,
 * ties go to PuzzledPersonality's case order. A habit the player does not have at all ranks 0 where
 * PuzzledPersonality::zeroRanksNobody() says so. Only for 5+ solves.
 *
 * The same calculation picks every player's personality for the community counts ("about 1 in N share it",
 * GetYearRecapCommunityFacts) - PersonalityParityTest pins it against Postgres' percent_rank().
 */
readonly final class PersonalityCalculator
{
    /**
     * @param array<mixed> $habits the payload's `habits`: personality value => ratio
     * @param array<string, RankDistribution> $distributions personality value => the community distribution
     */
    public function pick(int $solves, array $habits, array $distributions): null|PuzzledPersonality
    {
        if ($solves < PuzzledTier::FULL_FROM_SOLVES) {
            return null;
        }

        $winner = null;
        $best = -1.0;

        foreach (PuzzledPersonality::cases() as $personality) {
            $ratio = $habits[$personality->value] ?? null;
            $distribution = $distributions[$personality->value] ?? null;

            if ((is_int($ratio) === false && is_float($ratio) === false) || $distribution === null) {
                return null;
            }

            $percentile = $this->percentile($personality, (float) $ratio, $distribution);

            // Strictly greater: an equal percentile keeps the earlier personality (the fixed tie order)
            if ($percentile > $best) {
                $best = $percentile;
                $winner = $personality;
            }
        }

        return $winner;
    }

    public function percentile(PuzzledPersonality $personality, float $ratio, RankDistribution $distribution): float
    {
        if ($ratio <= 0.0 && $personality->zeroRanksNobody()) {
            return 0.0;
        }

        return $distribution->percentRank($ratio);
    }
}
