<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

use DateTimeImmutable;

readonly final class RecapPuzzleOnDay
{
    public function __construct(
        public RecapPuzzle $puzzle,
        public DateTimeImmutable $date,
    ) {
    }
}
