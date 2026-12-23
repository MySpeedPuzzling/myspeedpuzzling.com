<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * One round in an e-mail of a registration by rounds (CompetitionRegistrationMailer)
 */
final readonly class RegistrationEmailRound
{
    public function __construct(
        public string $name,
        public DateTimeImmutable $startsAt,
        public string $timezone,
        public bool $startTimeKnown,
        public bool $dayKnown,
        // Null = the person holds a place
        public null|int $waitlistPosition = null,
    ) {
    }
}
