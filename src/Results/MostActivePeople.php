<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CommunityPeriod;

/**
 * The Community page's Most active lists, one per period (docs/features/home-feed/phase-1-community.md).
 */
readonly final class MostActivePeople
{
    /**
     * @param array<string, list<MostActivePerson>> $lists by CommunityPeriod value
     * @param array<string, DateTimeImmutable> $periodStarts the stored window start by CommunityPeriod value, when known
     */
    public function __construct(
        private array $lists,
        private array $periodStarts = [],
    ) {
    }

    /**
     * Where the cron's window for the period began (community_period_stats) - null before its first run.
     */
    public function periodStart(CommunityPeriod $period): null|DateTimeImmutable
    {
        return $this->periodStarts[$period->value] ?? null;
    }

    /**
     * @return list<MostActivePerson>
     */
    public function forPeriod(CommunityPeriod $period): array
    {
        return $this->lists[$period->value] ?? [];
    }
}
