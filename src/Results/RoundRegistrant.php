<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * A person with a place in a round or waiting for it (GetRoundRegistrations) - the organiser's record of the person
 */
readonly final class RoundRegistrant
{
    public function __construct(
        public string $participantId,
        public string $roundId,
        public string $name,
        public null|CountryCode $country,
        public RegistrationStatus $status,
        public null|DateTimeImmutable $registeredAt,
        // Also of a payment from before the person cancelled and asked again
        public null|DateTimeImmutable $paidAt,
        public null|DateTimeImmutable $checkedInAt,
        // 1-based, only while waiting
        public null|int $waitlistPosition,
        // The division of the entry, else the one they named when registering
        public null|string $division,
        public null|string $teamName,
        // The person may give the place back by themselves (RoundRegistrations::cancelRefusal())
        public bool $isOwnChoice,
        public bool $isFixed,
        // Registered by themselves and still on the event's waitlist: without a wait nothing is left of the registration
        public bool $isOnlyWaiting,
    ) {
    }

    public function isWaiting(): bool
    {
        return $this->status === RegistrationStatus::Waitlisted;
    }

    public function isPaid(): bool
    {
        return $this->status === RegistrationStatus::Paid;
    }

    public function isCancellable(): bool
    {
        return $this->isOwnChoice && $this->isFixed === false;
    }
}
