<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Message\TellPortionOfMonthReady;
use SpeedPuzzling\Web\Query\GetMonthReadyToTell;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Who they are was read before this transaction began: asked again whether they are still to be told
 */
#[AsMessageHandler]
readonly final class TellPortionOfMonthReadyHandler
{
    public function __construct(
        private GetMonthReadyToTell $getMonthReadyToTell,
        private NotificationRepository $notificationRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many were told
     */
    public function __invoke(TellPortionOfMonthReady $message): int
    {
        $now = $this->clock->now();
        $readerIds = $this->getMonthReadyToTell->untold($message->readerIds, $now);

        foreach ($readerIds as $readerId) {
            $this->notificationRepository->save(new Notification(id: Uuid::uuid7(), player: $this->playerRepository->get($readerId), type: NotificationType::MonthReady, notifiedAt: $now));
        }

        return count($readerIds);
    }
}
