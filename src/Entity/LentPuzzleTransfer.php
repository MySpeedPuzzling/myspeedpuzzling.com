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
use SpeedPuzzling\Web\Value\TransferType;

#[Entity]
class LentPuzzleTransfer
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|LentPuzzle $lentPuzzle,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $fromPlayer,
        #[Immutable]
        #[Column(type: Types::STRING, nullable: true, length: 200)]
        public null|string $fromPlayerName,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $toPlayer,
        #[Immutable]
        #[Column(type: Types::STRING, nullable: true, length: 200)]
        public null|string $toPlayerName,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $transferredAt,
        #[Immutable]
        #[Column(type: Types::STRING, enumType: TransferType::class)]
        public TransferType $transferType,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Puzzle $puzzle = null,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $ownerPlayer = null,
        #[Immutable]
        #[Column(type: Types::STRING, nullable: true, length: 200)]
        public null|string $ownerName = null,
        // A loan of an organization's puzzle (organization-collections.md O7): the club is the owner, and the side of
        // the club (from on a lend, to on a return) names no player
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Organization $organization = null,
        // The organization's collection it was lent from at this very hand-over (organization-collections.md O23): a librarian is
        // offered only the borrowers of theirs. Null before that was kept, and once the collection is gone - the row stays
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Collection $collection = null,
    ) {
    }

    /**
     * An organization's loan came back and that was undone (PutClubLoanBackHandler): the return had taken the loan off its
     * hand-overs, this is one of them.
     */
    public function returnTakenBack(LentPuzzle $loan): void
    {
        $this->lentPuzzle = $loan;
    }

    /**
     * Somebody without an account asked an organization to take their typed name off its history (RemoveBorrowerFromHistoryHandler).
     * The step stays, with nobody on that side - like after a deleted account.
     */
    public function borrowerNameRemoved(string $name): void
    {
        if ($this->fromPlayer === null && trim((string) $this->fromPlayerName) === $name) {
            $this->fromPlayerName = null;
        }

        if ($this->toPlayer === null && trim((string) $this->toPlayerName) === $name) {
            $this->toPlayerName = null;
        }
    }

    /**
     * A merge moved this transfer onto the survivor (a bulk update, ApprovePuzzleMergeRequestHandler) and was undone -
     * back on the puzzle it was recorded for (RevertPuzzleMergeRequestHandler).
     */
    public function puzzleMergeReverted(Puzzle $restoredPuzzle): void
    {
        $this->puzzle = $restoredPuzzle;
    }
}
