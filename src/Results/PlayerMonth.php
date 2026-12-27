<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One month of "My months" (Query\GetPlayerMonths): how many solves the Calendar lists under it, and a few of their puzzles.
 */
readonly final class PlayerMonth
{
    public function __construct(
        public int $year,
        public int $month,
        public int $solves,
        /** @var list<PlayerMonthPicture> The newest first, each puzzle once */
        public array $pictures,
    ) {
    }

    public function firstDay(): DateTimeImmutable
    {
        return new DateTimeImmutable(sprintf('%04d-%02d-01', $this->year, $this->month));
    }
}
