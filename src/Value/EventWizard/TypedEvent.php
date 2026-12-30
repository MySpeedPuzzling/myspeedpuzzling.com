<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\EventWizard;

use DateTimeImmutable;

/**
 * What is typed about a new event so far - enough to ask "Is it one of these?" (SameEventRule): the name, the day and the
 * country (or online).
 */
readonly final class TypedEvent
{
    public function __construct(
        public string $name,
        public DateTimeImmutable $day,
        public bool $isOnline,
        // Lower case, null for an online event without one
        public null|string $countryCode,
        public null|string $location,
    ) {
    }
}
