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
    public RegistrationStatus $status;
    public null|DateTimeImmutable $paidAt;

    public function __construct(
        public string $participantId,
        public string $roundId,
        public string $name,
        public null|CountryCode $country,
        public null|DateTimeImmutable $registeredAt,
        // What pays for the place - noted for this round, or for another one they have no place in any more (RoundPayments)
        public null|RoundPayment $payment,
        public null|DateTimeImmutable $checkedInAt,
        // 1-based, only while waiting
        public null|int $waitlistPosition,
        // The division of the entry, else the one they named when registering
        public null|string $division,
        public null|string $teamName,
        // The person may give the place back by themselves (isCancellable())
        public bool $isOwnChoice,
        public bool $isFixed,
        // Registered by themselves and still on the event's waitlist: without a wait nothing is left of the registration
        public bool $isOnlyWaiting,
        // On the event's waitlist: a place in the round takes one of the event's too
        public bool $hasNoSpot = false,
    ) {
        $this->status = match (true) {
            $waitlistPosition !== null => RegistrationStatus::Waitlisted,
            $payment !== null => RegistrationStatus::Paid,
            default => RegistrationStatus::Reserved,
        };
        $this->paidAt = $payment?->paidAt;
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

    /** They asked for it themselves - on a name of the organiser's list it goes when they let go of the name */
    public function wasAskedForByThem(): bool
    {
        return $this->registeredAt !== null && $this->isFixed === false;
    }
}
