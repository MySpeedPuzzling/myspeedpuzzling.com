<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueSideWeekResponse
{
    public function __construct(
        public int $week,
        public null|int $value,
        public null|string $valueText,
    ) {
    }
}
