<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\SkillTierStanding;

/**
 * "from Top 4.7% on 21 Dec": the player's share a week ago, beside today's
 */
readonly final class SkillShareBefore
{
    public function __construct(
        public DateTimeImmutable $day,
        public float $percentile,
    ) {
    }

    /**
     * How many points the written share moved up since: 0.6 from "Top 4.7%" to "Top 4.1%", 0.0 when both read the same
     */
    public function gainedTo(float $percentile): float
    {
        return round(SkillTierStanding::shareOf($this->percentile) - SkillTierStanding::shareOf($percentile), 1);
    }
}
