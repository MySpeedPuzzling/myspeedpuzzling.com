<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Today is the day to remind them of this result (docs/features/quiet-notices.md "A year ago today")
 */
readonly final class YearAgoToTell
{
    public function __construct(
        public string $playerId,
        public string $timeId,
    ) {
    }
}
