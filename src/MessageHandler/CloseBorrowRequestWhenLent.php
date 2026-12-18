<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Events\LendingTransferCompleted;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Value\TransferType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The puzzle changed hands - "Lend to …" by the owner or "I've got it" by the asker - so the asker's open borrow request
 * for it at that owner is done (docs/features/wishlist-availability.md). Also one still waiting: the two agreed some
 * other way. Runs in the lending handler's transaction (LendingTransferCompleted is routed sync).
 */
#[AsMessageHandler]
readonly final class CloseBorrowRequestWhenLent
{
    public function __construct(
        private BorrowRequestRepository $borrowRequestRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(LendingTransferCompleted $event): void
    {
        if ($event->transferType === TransferType::Return || $event->toPlayerId === null) {
            return;
        }

        // A club lent it: its asks close the same way (docs/features/collections/organization-collections.md O14)
        if ($event->organizationId !== null) {
            $items = $this->borrowRequestRepository->openItemsForOrganization(
                $event->toPlayerId->toString(),
                $event->organizationId->toString(),
                $event->puzzleId->toString(),
            );
        } elseif ($event->ownerPlayerId !== null) {
            $items = $this->borrowRequestRepository->openItemsFor(
                $event->toPlayerId->toString(),
                $event->ownerPlayerId->toString(),
                $event->puzzleId->toString(),
            );
        } else {
            return;
        }

        foreach ($items as $item) {
            $item->markLent($this->clock->now());
        }
    }
}
