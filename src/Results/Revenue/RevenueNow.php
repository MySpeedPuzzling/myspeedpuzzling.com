<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Revenue;

use DateTimeImmutable;

/**
 * What the Revenue page says whatever period is chosen, counted at one moment
 */
final readonly class RevenueNow
{
    /**
     * @param list<RevenueMonth> $months the newest last
     */
    public function __construct(
        public DateTimeImmutable $at,
        public MrrGrowth $mrr,
        public array $months,
    ) {
    }
}
