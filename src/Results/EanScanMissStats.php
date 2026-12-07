<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The line above the "Unknown barcodes" lists (GetEanScanMisses::stats()): misses recorded lately, and how many of the
 * last 30 days' codes are on a puzzle by now.
 */
readonly final class EanScanMissStats
{
    public function __construct(
        public int $missesLast7Days,
        public int $missesLast30Days,
        public int $codesLast30Days,
        public int $codesLast30DaysResolved,
    ) {
    }

    public function resolvedPercent(): int
    {
        return $this->codesLast30Days === 0 ? 0 : (int) round(100 * $this->codesLast30DaysResolved / $this->codesLast30Days);
    }
}
