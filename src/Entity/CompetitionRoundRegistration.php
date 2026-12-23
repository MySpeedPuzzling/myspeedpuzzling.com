<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\RegistrationStatus;

/**
 * What a person asked for in one round of an event where people choose their rounds
 * (docs/features/competitions-management/registration.md "Per round"). It never says who plays the round: a place is a
 * CompetitionParticipantRound, and whoever waits has none - so nothing that reads the entries can show them. The two are
 * read together by RoundRegistrationState.
 */
#[Entity]
#[UniqueConstraint(name: 'competition_round_registration_unique', columns: ['participant_id', 'round_id'])]
class CompetitionRoundRegistration
{
    // Null = cancelled; the row stays for the organiser's record of a payment
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 20, nullable: true, enumType: RegistrationStatus::class)]
    public null|RegistrationStatus $status = null;

    // When the person asked for the round themselves - null = the organiser put them there
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $registeredAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $paidAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $checkedInAt = null;

    // The division the person named - given to a solo entry with the place, only told to the organiser in a pair/team round
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|CompetitionDivision $division = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
    ) {
    }

    /**
     * The person asks for the round (again): a fresh registration at the end of the queue, not paid, not checked in - when it
     * was paid before stays, the organiser's record of a payment they hold (like CompetitionParticipant::register()).
     */
    public function register(bool $waitlisted, null|CompetitionDivision $division, DateTimeImmutable $at): void
    {
        $this->status = $waitlisted ? RegistrationStatus::Waitlisted : RegistrationStatus::Reserved;
        $this->division = $division;
        $this->registeredAt = $at;
        $this->checkedInAt = null;
    }

    /** The wait is over for good: the caller makes the entry */
    public function givePlace(): void
    {
        if ($this->status === RegistrationStatus::Waitlisted) {
            $this->status = RegistrationStatus::Reserved;
        }
    }

    public function cancel(): void
    {
        $this->status = null;
        $this->checkedInAt = null;
    }

    public function markPaid(DateTimeImmutable $at): void
    {
        $this->status = RegistrationStatus::Paid;
        $this->paidAt = $at;
    }

    public function unmarkPaid(): void
    {
        $this->status = RegistrationStatus::Reserved;
        $this->paidAt = null;
    }

    public function checkIn(DateTimeImmutable $at): void
    {
        $this->checkedInAt ??= $at;
    }

    public function undoCheckIn(): void
    {
        $this->checkedInAt = null;
    }

    /** The payment is for another round of the person now, or for the event (RoundRegistrations) - nothing is left of it here */
    public function movePaymentAway(): void
    {
        $this->status = null;
        $this->paidAt = null;
    }

    /**
     * The same person goes on with another row (RoundRegistrations::moveOwnChoices()): what they had on the old one comes
     * to this one - the earlier turn in the queue, a payment never lost
     */
    public function takeOver(self $old, bool $hasPlace): void
    {
        if ($this->status !== RegistrationStatus::Paid) {
            $this->status = match (true) {
                $old->status === RegistrationStatus::Paid => RegistrationStatus::Paid,
                $hasPlace => RegistrationStatus::Reserved,
                default => RegistrationStatus::Waitlisted,
            };
            $this->paidAt = $old->status === RegistrationStatus::Paid ? $old->paidAt : $this->paidAt;
        }

        $this->registeredAt = min($this->registeredAt ?? $old->registeredAt, $old->registeredAt);
        $this->division ??= $old->division;
        $this->checkedInAt ??= $old->checkedInAt;
        $old->status = null;
        $old->paidAt = null;
        $old->checkedInAt = null;
    }

    public function wasAskedForByThePerson(): bool
    {
        return $this->registeredAt !== null;
    }
}
