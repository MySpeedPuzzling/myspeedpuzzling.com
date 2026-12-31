<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * Somebody who wants to hear of their finished month and did not yet
 */
readonly final class MonthReadyToTell
{
    public function __construct(
        public string $playerId,
        public null|string $timezone,
        public null|CountryCode $country,
        public DateTimeImmutable $saidYesAt,
    ) {
    }
}
