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
 * A puzzle out of its owner's hands right now - a return deletes the row. The owner is a player, a name typed for
 * somebody without an account, or an organization (organization-collections.md O7: `ownerPlayer` and `ownerName` null)
 * - one open loan per owner and puzzle.
 */
#[Entity]
#[UniqueConstraint(columns: ['owner_player_id', 'puzzle_id'])]
#[UniqueConstraint(columns: ['organization_id', 'puzzle_id'])]
class LentPuzzle
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true)]
    public null|Organization $organization = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Puzzle $puzzle,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $ownerPlayer,
        #[Immutable]
        #[Column(type: Types::STRING, nullable: true, length: 200)]
        public null|string $ownerName,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $currentHolderPlayer,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, nullable: true, length: 200)]
        public null|string $currentHolderName,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $lentAt,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::TEXT, nullable: true, length: 500)]
        public null|string $notes = null,
    ) {
    }

    public static function ofOrganization(
        UuidInterface $id,
        Puzzle $puzzle,
        Organization $organization,
        null|Player $holder,
        null|string $holderName,
        DateTimeImmutable $lentAt,
        null|string $notes,
    ): self {
        $loan = new self($id, $puzzle, null, null, $holder, $holder === null ? $holderName : null, $lentAt, $notes);
        $loan->organization = $organization;

        return $loan;
    }

    public function isOrganizations(): bool
    {
        return $this->organization !== null;
    }

    /**
     * The holder's collection became the organization's and this puzzle went out of it (AttachCollectionToOrganization):
     * the club lends it now.
     */
    public function becomeTheOrganizations(Organization $organization): void
    {
        $this->organization = $organization;
        $this->ownerPlayer = null;
    }

    /**
     * The collection went back to its holder (DetachCollectionFromOrganization): the loan is theirs again.
     */
    public function becomeThePlayers(Player $owner): void
    {
        $this->organization = null;
        $this->ownerPlayer = $owner;
    }

    public function changeCurrentHolder(null|Player $player, null|string $name): void
    {
        $this->currentHolderPlayer = $player;
        $this->currentHolderName = $player === null ? $name : null;
    }

    public function changeNotes(null|string $notes): void
    {
        $this->notes = $notes;
    }
}
