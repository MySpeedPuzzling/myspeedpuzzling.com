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
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\OnlineAdvanceRequestStatus;

/**
 * A name typed at a round's private address for solving in advance (docs/features/online-competitions/venue-parts.md §7),
 * waiting for a host. **Every** typed name waits and gets the same answer - whether it is on the list, taken or unknown -
 * so the address says nothing about who takes part; a host says who it is. `waitToken` is the address the person comes back
 * to for the answer.
 */
#[Entity]
class OnlineAdvanceRequest
{
    public const int NAME_MAX_LENGTH = 255;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: OnlineAdvanceRequestStatus::class)]
    public OnlineAdvanceRequestStatus $status = OnlineAdvanceRequestStatus::Pending;

    // Who the host said it is
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|CompetitionParticipant $participant = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $answeredAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH)]
        public string $typedName,
        // The signed-in player who asked - null for a guest
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Player $player,
        #[Immutable]
        #[Column(length: 32, unique: true)]
        public string $waitToken,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    public function admit(CompetitionParticipant $participant, DateTimeImmutable $now): void
    {
        $this->status = OnlineAdvanceRequestStatus::Admitted;
        $this->participant = $participant;
        $this->answeredAt = $now;
    }

    /**
     * The person's name was deleted for good (hidden-names.md "Deleting a name")
     */
    public function deleteName(string $deletedName): void
    {
        $this->typedName = $deletedName;
    }

    public function decline(DateTimeImmutable $now): void
    {
        $this->status = OnlineAdvanceRequestStatus::Declined;
        $this->answeredAt = $now;
    }
}
