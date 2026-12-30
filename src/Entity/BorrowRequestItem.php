<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;

/**
 * One puzzle of a borrow request and where it stands (docs/features/wishlist-availability.md). The asker and owner are
 * copied from the request so that "one waiting ask per asker, owner and puzzle" can be a unique index
 * (custom_borrow_item_one_waiting) and the asker's wishlist reads its open asks without the request table
 * (custom_borrow_item_asker_open).
 */
#[Entity]
#[UniqueConstraint(name: 'borrow_request_item_request_puzzle_unique', columns: ['request_id', 'puzzle_id'])]
#[Index(name: 'borrow_request_item_owner_puzzle', columns: ['owner_id', 'puzzle_id'])]
#[Index(name: 'borrow_request_item_organization_puzzle', columns: ['organization_id', 'puzzle_id'])]
class BorrowRequestItem
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 20, enumType: BorrowRequestItemStatus::class)]
    public BorrowRequestItemStatus $status = BorrowRequestItemStatus::Waiting;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $answeredAt = null;

    /**
     * Who answered a club's ask, on its team or a librarian (organization-collections.md O25, O30) - for the team alone, anybody
     * else reads the organization. Null = asked of a player (the owner answers), answered before 2026-12-30, or an account that is gone.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $answeredBy = null;

    // Withdrawn, expired or lent
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $closedAt = null;

    #[Immutable]
    #[ManyToOne]
    #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public Player $asker;

    // Null on a request asked of an organization (BorrowRequest::$organization)
    #[Immutable]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|Player $owner;

    #[Immutable]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public null|Organization $organization;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public BorrowRequest $request,
        // Changes only when the puzzle is merged into another one (puzzleMergedInto())
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        // The organization's collection it was asked from; null = asked of a player, or not known (asked before 2026-12-30)
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Collection $collection = null,
        // The asker was told that the collection's librarians read it too (organization-collections.md O30). What they were told
        // decides: a switch turned on later opens nothing that was asked before
        #[Immutable]
        #[Column(options: ['default' => false])]
        public bool $librariansRead = false,
    ) {
        $this->asker = $request->asker;
        $this->owner = $request->owner;
        $this->organization = $request->organization;
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    /**
     * The owner's answer. Only a waiting puzzle is answered - a second answer, or one after the asker withdrew, changes
     * nothing (a resent answer form is harmless). True = it changed. Who answered is kept for a club's ask alone.
     */
    public function answer(BorrowRequestItemStatus $answer, Player $by, DateTimeImmutable $now): bool
    {
        if ($answer->isAnswer() === false) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an answer to a borrow request.', $answer->value));
        }

        if ($this->status !== BorrowRequestItemStatus::Waiting) {
            return false;
        }

        $this->status = $answer;
        $this->answeredAt = $now;
        $this->answeredBy = $this->organization !== null ? $by : null;

        return true;
    }

    public function withdraw(DateTimeImmutable $now): bool
    {
        return $this->close(BorrowRequestItemStatus::Withdrawn, $now);
    }

    /**
     * Withdrawn while it waited for an answer: Undo makes it wait again.
     */
    public function canWaitAgain(): bool
    {
        return $this->status === BorrowRequestItemStatus::Withdrawn && $this->answeredAt === null;
    }

    public function waitAgain(): void
    {
        if ($this->canWaitAgain()) {
            $this->status = BorrowRequestItemStatus::Waiting;
            $this->closedAt = null;
        }
    }

    public function expire(DateTimeImmutable $now): bool
    {
        return $this->close(BorrowRequestItemStatus::Expired, $now);
    }

    /**
     * The puzzle changed hands (LendPuzzleToPlayer / BorrowPuzzleFromPlayer) - also while it was still waiting: the
     * two agreed some other way. Then whoever recorded the loan for the club has answered the ask with it.
     */
    public function markLent(DateTimeImmutable $now, null|Player $recordedForTheClubBy = null): bool
    {
        $wasWaiting = $this->status === BorrowRequestItemStatus::Waiting;

        if ($this->close(BorrowRequestItemStatus::Lent, $now) === false) {
            return false;
        }

        if ($wasWaiting && $this->organization !== null) {
            $this->answeredBy = $recordedForTheClubBy;
        }

        return true;
    }

    /**
     * The puzzle was merged into the survivor of a puzzle merge (ApprovePuzzleMergeRequestHandler).
     */
    public function puzzleMergedInto(Puzzle $survivor): void
    {
        $this->puzzle = $survivor;
    }

    private function close(BorrowRequestItemStatus $status, DateTimeImmutable $now): bool
    {
        if ($this->isOpen() === false) {
            return false;
        }

        $this->status = $status;
        $this->closedAt = $now;

        return true;
    }
}
