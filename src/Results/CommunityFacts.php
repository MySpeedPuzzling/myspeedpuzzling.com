<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CommunityScope;

/**
 * The Community page's facts of one scope, every period (docs/features/home-feed/phase-1-community.md). A period the
 * cron has not computed yet (the first quarter of an hour after a deploy) is missing - the page then shows no facts.
 */
readonly final class CommunityFacts
{
    /**
     * @param array<string, CommunityPeriodFacts> $periods by CommunityPeriod value
     */
    public function __construct(
        public CommunityScope $scope,
        public array $periods,
    ) {
    }

    public function forPeriod(CommunityPeriod $period): null|CommunityPeriodFacts
    {
        return $this->periods[$period->value] ?? null;
    }

    public function isComputed(): bool
    {
        return count($this->periods) === count(CommunityPeriod::cases());
    }
}
