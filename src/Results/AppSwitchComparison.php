<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Averages per player over GetAppStatistics::COMPARED_DAYS before and after their first day in an app.
 */
readonly final class AppSwitchComparison
{
    public function __construct(
        public int $players,
        public float $activeDaysBefore,
        public float $activeDaysAfter,
        public float $resultsBefore,
        public float $resultsAfter,
    ) {
    }
}
