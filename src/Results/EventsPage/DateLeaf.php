<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventsPage;

use DateTimeImmutable;

/**
 * The date tile at the start of a row: weekday(s), day(s), month(s); "TBA" without a date. `to` is null for one day, a
 * long-running occurrence (only the first day shows) and a month roll-up (the first date shows).
 */
readonly final class DateLeaf
{
    public function __construct(
        public null|DateTimeImmutable $from,
        public null|DateTimeImmutable $to,
    ) {
    }
}
