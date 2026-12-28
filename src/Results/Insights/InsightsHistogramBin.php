<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Insights;

use SpeedPuzzling\Web\Services\Insights\HistogramBuilder;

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

    /**
     * An end bar holds everything beyond it too: "more than 55 % slower", never "55-60 %"
     */
    public function isEnd(): bool
    {
        return $this->fromPercent === -HistogramBuilder::RANGE_PERCENT || $this->toPercent === HistogramBuilder::RANGE_PERCENT;
    }
}
