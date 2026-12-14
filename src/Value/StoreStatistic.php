<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One number of a store's report: a row of app_metric_day.
 */
readonly final class StoreStatistic
{
    public string $segment;

    public function __construct(
        /** Y-m-d, the store's own day */
        public string $day,
        public AppMetric $metric,
        /** IosApp or AndroidApp */
        public ClientDevice $app,
        public int $value,
        string $segment = '',
    ) {
        $this->segment = mb_substr($segment, 0, 64);
    }
}
