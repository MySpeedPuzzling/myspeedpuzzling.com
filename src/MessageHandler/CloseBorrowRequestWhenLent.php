<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Events\LendingTransfersCompleted;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\TransferType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The puzzle changed hands - "Lend to …" by the owner or "I've got it" by the asker - so the asker's open borrow request
 * for it at that owner is done (docs/features/wishlist-availability.md). Also one still waiting: the two agreed some
 * other way. Runs in the lending handler's transaction (LendingTransfersCompleted is routed sync).
 */
#[AsMessageHandler]
readonly final class CloseBorrowRequestWhenLent
{
    public function __construct(
        private BorrowRequestRepository $borrowRequestRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(LendingTransfersCompleted $event): void
    {
        /** @var array<string, array{asker: string, owner: null|string, organization: null|string, by: null|string, puzzles: list<string>}> $lent */
        $lent = [];

        foreach ($event->transfers as $transfer) {
            // Back at its owner, or with somebody who has no account
            if ($transfer->transferType === TransferType::Return || $transfer->toPlayerId === null) {
                continue;
            }

            $asker = $transfer->toPlayerId->toString();
            // A club lent it: its asks close the same way (docs/features/collections/organization-collections.md O14)
            $organization = $transfer->organizationId?->toString();
            $owner = $organization === null ? $transfer->ownerPlayerId?->toString() : null;
            // Somebody who passes on what they have borrowed records it for themselves, not for the club
            $recordedBy = $organization !== null && $transfer->fromPlayerId?->equals($transfer->actingPlayerId) !== true
                ? $transfer->actingPlayerId->toString()
                : null;
            $key = $asker . '|' . ($organization ?? $owner ?? '') . '|' . $recordedBy;
            $lent[$key] ??= ['asker' => $asker, 'owner' => $owner, 'organization' => $organization, 'by' => $recordedBy, 'puzzles' => []];
            $lent[$key]['puzzles'][] = $transfer->puzzleId->toString();
        }

        foreach ($lent as ['asker' => $asker, 'owner' => $owner, 'organization' => $organization, 'by' => $recordedBy, 'puzzles' => $puzzleIds]) {
            $items = match (true) {
                $organization !== null => $this->borrowRequestRepository->openItemsForOrganization($asker, $organization, $puzzleIds),
                $owner !== null => $this->borrowRequestRepository->openItemsFor($asker, $owner, $puzzleIds),
                default => [],
            };

            foreach ($items as $item) {
                $item->markLent($this->clock->now(), $recordedBy !== null ? $this->playerRepository->get($recordedBy) : null);
            }
        }
    }
}
