<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The result a line "A year ago today" is about (docs/features/quiet-notices.md)
 */
readonly final class ToldYearAgo
{
    public function __construct(
        public string $timeId,
        public string $puzzleName,
        public DateTimeImmutable $finishedOn,
    ) {
    }

    /**
     * Whole years, whatever the zones of the two: it was told on the same day of the year
     */
    public function yearsBefore(DateTimeImmutable $toldAt): int
    {
        return (int) round(($toldAt->getTimestamp() - $this->finishedOn->getTimestamp()) / (365.2425 * 86400));
    }
}
