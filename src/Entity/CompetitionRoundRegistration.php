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

/**
 * What is noted of a person and one round where people choose their rounds (docs/features/competitions-management/
 * registration.md "Per round"): that they asked for it, that they wait for it, that they paid, that they are here. Each is
 * a fact of its own and none overwrites another. Whether they have a place is not said here: a place is a
 * CompetitionParticipantRound, and whoever waits has none - so nothing that reads the entries can show them. What the
 * facts mean together is told by GetRoundRegistrations.
 */
#[Entity]
#[UniqueConstraint(name: 'competition_round_registration_unique', columns: ['participant_id', 'round_id'])]
class CompetitionRoundRegistration
{
    // When the person asked for the round themselves - null = the organiser put them there, or they gave it back
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $registeredAt = null;

    // Their turn in the round's queue. A place they get another way than from the organiser's "Give a place" leaves it: it
    // rests under the place, and they wait again when the place is taken back
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $waitingSince = null;

    // One payment for one round. It stays here also without the place; what it pays for then: RoundPayments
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
        // Null = a payment only: its round was deleted, or it was noted before they had any
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionRound $round,
    ) {
    }

    /**
     * The person asks for the round (again), with a place or a turn in the queue
     */
    public function askFor(bool $waits, null|CompetitionDivision $division, DateTimeImmutable $at): void
    {
        $this->registeredAt = $at;
        $this->waitingSince = $waits ? $at : null;
        $this->division = $division;
        $this->checkedInAt = null;
    }

    /** Put on the round's waitlist by the event's own (RoundRegistrations::takeOverFromEvent()) */
    public function waitSince(DateTimeImmutable $since, null|CompetitionDivision $division): void
    {
        $this->registeredAt ??= $since;
        $this->waitingSince = $since;
        $this->division ??= $division;
        $this->checkedInAt = null;
    }

    /** For good: the organiser gives the place, or nobody waits for rounds any more */
    public function endWait(): void
    {
        $this->waitingSince = null;
    }

    /** They give the round back - not what they paid: a payment goes by takePaymentBack() only */
    public function giveBack(): void
    {
        $this->registeredAt = null;
        $this->waitingSince = null;
        $this->checkedInAt = null;
    }

    /** Whoever chose it lets go of the name, and the place stays - in a pair or team, with a result: it is the organiser's now */
    public function leaveToTheOrganiser(): void
    {
        $this->registeredAt = null;
        $this->waitingSince = null;
    }

    public function pay(DateTimeImmutable $at): void
    {
        $this->paidAt ??= $at;
    }

    public function takePaymentBack(): void
    {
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

    /**
     * The same person goes on with this row instead of the old one (RoundRegistrations::moveOwnChoices()): the earlier turn
     * in the queue, the division and the check-in come along. What they paid is moved apart from it.
     */
    public function takeOver(self $old): void
    {
        $this->registeredAt = self::earlier($this->registeredAt, $old->registeredAt);
        $this->waitingSince = self::earlier($this->waitingSince, $old->waitingSince);
        $this->division ??= $old->division;
        $this->checkedInAt ??= $old->checkedInAt;
        $old->giveBack();
    }

    /** As it was before the organiser's yes that they take back (ApprovalUndo) */
    public function goBackTo(
        null|DateTimeImmutable $registeredAt,
        null|DateTimeImmutable $waitingSince,
        null|DateTimeImmutable $paidAt,
        null|DateTimeImmutable $checkedInAt,
        null|CompetitionDivision $division,
    ): void {
        $this->registeredAt = $registeredAt;
        $this->waitingSince = $waitingSince;
        $this->paidAt = $paidAt;
        $this->checkedInAt = $checkedInAt;
        $this->division = $division;
    }

    /** The round is being deleted: only the payment is left */
    public function letGoOfTheRound(): void
    {
        $this->giveBack();
        $this->round = null;
        $this->division = null;
    }

    private static function earlier(null|DateTimeImmutable $one, null|DateTimeImmutable $other): null|DateTimeImmutable
    {
        return $one === null || $other === null ? $one ?? $other : min($one, $other);
    }
}
