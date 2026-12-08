<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CommunityPeriod;

/**
 * The Community page's Most active lists, one per period (docs/features/home-feed/phase-1-community.md).
 */
readonly final class MostActivePeople
{
    /**
     * @param array<string, list<MostActivePerson>> $lists by CommunityPeriod value
     */
    public function __construct(
        private array $lists,
    ) {
    }

    /**
     * @return list<MostActivePerson>
     */
    public function forPeriod(CommunityPeriod $period): array
    {
        return $this->lists[$period->value] ?? [];
    }
}
