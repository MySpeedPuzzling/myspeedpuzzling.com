<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * A borrow request as one of its two sides sees it (GetBorrowRequests): the other person (asker for the owner, owner
 * for the asker) and the puzzles with their status. A private counterpart is named - asking was their consent, and an
 * owner was only asked while the asker could see them - but never shown by their picture or linked.
 */
final readonly class BorrowRequestOverview
{
    /**
     * @param list<BorrowRequestItemOverview> $items
     */
    public function __construct(
        public string $requestId,
        public string $askerId,
        public null|string $ownerId,
        // A club's ask (docs/features/collections/organization-collections.md O14): its asker sees the organization
        public null|string $organizationId,
        public null|string $organizationName,
        public null|string $organizationSlug,
        public null|string $counterpartId,
        public null|string $counterpartName,
        public null|string $counterpartCode,
        public null|string $counterpartAvatar,
        public bool $counterpartIsPrivate,
        public null|string $note,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $expiresAt,
        // A chat about it is open. For a librarian: one of their own
        public bool $replied,
        public array $items,
        // Read by a librarian of the organization's collection: `items` are the ones asked for from it, the others are not told (O30)
        public bool $isForLibrarian = false,
    ) {
    }

    public function counterpartDisplayName(): string
    {
        // The asker of a club's ask has the organization on the other side, never a team member
        if ($this->counterpartCode === null) {
            return $this->organizationName ?? '';
        }

        return PlayerDisplayName::of($this->counterpartName, $this->counterpartCode);
    }

    public function isOrganizations(): bool
    {
        return $this->organizationId !== null;
    }

    /**
     * Whoever answers may be a librarian, whose yes opens no chat (O30): the asker is told what happens then
     */
    public function mayBeAnsweredByLibrarians(): bool
    {
        return array_any($this->items, static fn (BorrowRequestItemOverview $item): bool => $item->librariansRead);
    }

    public function hasYes(): bool
    {
        return $this->countWithStatus(BorrowRequestItemStatus::Yes) > 0;
    }

    public function countWithStatus(BorrowRequestItemStatus ...$statuses): int
    {
        return count(array_filter($this->items, static fn (BorrowRequestItemOverview $item): bool => in_array($item->status, $statuses, true)));
    }

    public function isWaiting(): bool
    {
        return $this->countWithStatus(BorrowRequestItemStatus::Waiting) > 0;
    }

    public function isOpen(): bool
    {
        return $this->countWithStatus(BorrowRequestItemStatus::Waiting, BorrowRequestItemStatus::Yes) > 0;
    }
}
