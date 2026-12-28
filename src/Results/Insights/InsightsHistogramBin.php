<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Insights;

/**
 * One bar of the median histogram: results whose time was between fromPercent and toPercent off the puzzle's median
 * solver (negative = less time = faster). The end bars hold everything beyond ±60 %.
 */
readonly final class InsightsHistogramBin
{
    public function __construct(
        public int $fromPercent,
        public int $toPercent,
        public int $count,
    ) {
    }
}
