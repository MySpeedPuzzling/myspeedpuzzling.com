<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Revenue;

use DateTimeImmutable;

/**
 * One month of the Revenue page: the MRR at its end (this month: now) against the month before, and its revenue. Net,
 * whole crowns.
 */
final readonly class RevenueMonth
{
    public function __construct(
        public DateTimeImmutable $month,
        public int $mrr,
        public int $mrrBefore,
        public int $paying,
        public int $new,
        public int $ended,
        public RevenueSplit $revenue,
    ) {
    }

    public function growth(): int
    {
        return $this->mrr - $this->mrrBefore;
    }

    public function growthPercent(): null|float
    {
        return MrrGrowth::percent($this->growth(), $this->mrrBefore);
    }
}
