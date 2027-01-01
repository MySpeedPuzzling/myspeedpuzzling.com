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
        // The pair or team they are in or wait with, where one person registers the whole one - it is paid once for everybody
        public null|RegisteredTeam $team = null,
        // Has a place by the organisers' hand, and the pair or team they registered themselves rests under it: they look after no other
        public bool $hasTeamWaiting = false,
    ) {
        $paidWith = $payment ?? $team?->payment();
        $this->status = match (true) {
            $waitlistPosition !== null => RegistrationStatus::Waitlisted,
            $paidWith !== null => RegistrationStatus::Paid,
            default => RegistrationStatus::Reserved,
        };
        $this->paidAt = $paidWith?->paidAt;
    }

    /**
     * What is lost when they leave the round: their own payment - and the one of a pair or team that ends without them
     */
    public function paymentLostWithIt(): null|RoundPayment
    {
        return $this->payment ?? ($this->team?->people === 1 ? $this->team->ownPayments[0] ?? null : null);
    }

    /** Spots of the event a place in the round takes */
    public function spotsNeeded(): int
    {
        return ($this->hasNoSpot ? 1 : 0) + ($this->isWaiting() && $this->team !== null ? max(0, $this->team->places - 1) : 0);
    }

    public function isWaiting(): bool
    {
        return $this->status === RegistrationStatus::Waitlisted;
    }

    public function isPaid(): bool
    {
        return $this->status === RegistrationStatus::Paid;
    }

    /** Their own, or the pair or team they look after - also when somebody else registered it and handed it over */
    public function isCancellable(): bool
    {
        return ($this->isOwnChoice || $this->team?->isLedBy($this->participantId) === true) && $this->isFixed === false;
    }

    /** They asked for it themselves - on a name of the organiser's list it goes when they let go of the name */
    public function wasAskedForByThem(): bool
    {
        return $this->registeredAt !== null && $this->isFixed === false;
    }
}
