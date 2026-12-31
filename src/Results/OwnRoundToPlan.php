<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

readonly final class OwnRoundToPlan
{
    public function __construct(
        public string $id,
        public string $name,
        public null|GeneratedRoundName $generatedName,
        public DateTimeImmutable $startsAt,
        public bool $isDayKnown,
        public bool $isTimeKnown,
        public string $timezone,
        public null|int $minutesLimit,
        /** Only where players see it on the site too */
        public null|string $table,
    ) {
    }
}
