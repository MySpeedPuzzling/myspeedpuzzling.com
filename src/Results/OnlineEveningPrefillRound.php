<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\RoundCategory;

readonly final class OnlineEveningPrefillRound
{
    public function __construct(
        public RoundCategory $category,
        // "19:30" in the round's own zone, null = its time was not known
        public null|string $startTime,
        public null|int $minutesLimit,
        public null|int $teamSize,
    ) {
    }
}
