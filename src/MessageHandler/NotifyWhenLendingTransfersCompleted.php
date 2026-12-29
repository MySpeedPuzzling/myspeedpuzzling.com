<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Events\LendingTransfersCompleted;
use SpeedPuzzling\Web\Repository\LentPuzzleTransferRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\LendingTransfer;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\TransferType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class NotifyWhenLendingTransfersCompleted
{
    public function __construct(
        private LentPuzzleTransferRepository $transferRepository,
        private PlayerRepository $playerRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(LendingTransfersCompleted $event): void
    {
        foreach ($event->transfers as $transfer) {
            // A club's loan tells nobody for now: every notification below names a player as the owner
            // (docs/features/collections/organization-collections.md O18)
            if ($transfer->organizationId === null) {
                $this->notify($transfer);
            }
        }
    }

    private function notify(LendingTransfer $transfer): void
    {
        foreach ($this->determineRecipientsAndTypes($transfer) as $notificationData) {
            $this->entityManager->persist(new Notification(
                Uuid::uuid7(),
                $this->playerRepository->get($notificationData['playerId']->toString()),
                $notificationData['type'],
                $this->clock->now(),
                null,
                // Not in the database yet, known to the unit of work: no query
                $this->transferRepository->get($transfer->transferId->toString()),
            ));
        }
    }

    /**
     * @return array<array{playerId: UuidInterface, type: NotificationType}>
     */
    private function determineRecipientsAndTypes(LendingTransfer $transfer): array
    {
        $result = [];
        $acting = $transfer->actingPlayerId;

        switch ($transfer->transferType) {
            case TransferType::InitialLend:
                // Owner-initiated (lending to someone) → notify borrower
                if ($transfer->ownerPlayerId !== null && $acting->equals($transfer->ownerPlayerId) && $transfer->toPlayerId !== null) {
                    $result[] = [
                        'playerId' => $transfer->toPlayerId,
                        'type' => NotificationType::PuzzleLentToYou,
                    ];
                } elseif ($transfer->ownerPlayerId !== null && !$acting->equals($transfer->ownerPlayerId)) {
                // Borrower-initiated (borrowing from someone) → notify owner
                    $result[] = [
                        'playerId' => $transfer->ownerPlayerId,
                        'type' => NotificationType::PuzzleBorrowedFromYou,
                    ];
                }
                break;

            case TransferType::Pass:
                // Notify previous holder if they are not the actor
                if ($transfer->fromPlayerId !== null && !$acting->equals($transfer->fromPlayerId)) {
                    $result[] = [
                        'playerId' => $transfer->fromPlayerId,
                        'type' => NotificationType::PuzzlePassedFromYou,
                    ];
                }
                // Notify new holder if they are not the actor
                if ($transfer->toPlayerId !== null && !$acting->equals($transfer->toPlayerId)) {
                    $result[] = [
                        'playerId' => $transfer->toPlayerId,
                        'type' => NotificationType::PuzzlePassedToYou,
                    ];
                }
                // Notify owner if they are not the actor and not already notified as from/to
                if (
                    $transfer->ownerPlayerId !== null &&
                    !$acting->equals($transfer->ownerPlayerId) &&
                    ($transfer->fromPlayerId === null || !$transfer->ownerPlayerId->equals($transfer->fromPlayerId)) &&
                    ($transfer->toPlayerId === null || !$transfer->ownerPlayerId->equals($transfer->toPlayerId))
                ) {
                    $result[] = [
                        'playerId' => $transfer->ownerPlayerId,
                        'type' => NotificationType::YourPuzzleWasPassed,
                    ];
                }
                break;

            case TransferType::Return:
                // Holder returned the puzzle → notify owner
                if ($transfer->fromPlayerId !== null && $acting->equals($transfer->fromPlayerId) && $transfer->ownerPlayerId !== null) {
                    $result[] = [
                        'playerId' => $transfer->ownerPlayerId,
                        'type' => NotificationType::PuzzleReturnedToYou,
                    ];
                } elseif ($transfer->fromPlayerId !== null && !$acting->equals($transfer->fromPlayerId)) {
                // Owner took back the puzzle → notify holder
                    $result[] = [
                        'playerId' => $transfer->fromPlayerId,
                        'type' => NotificationType::PuzzleTakenBack,
                    ];
                }
                break;
        }

        return $result;
    }
}
