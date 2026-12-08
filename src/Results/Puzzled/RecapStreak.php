<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;

readonly final class RecapStreak
{
    public function __construct(
        public int $days,
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {
    }
}
