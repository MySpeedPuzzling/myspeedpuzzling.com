<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RecordStoreNotificationOutcome;
use SpeedPuzzling\Web\Repository\StoreNotificationRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordStoreNotificationOutcomeHandler
{
    public function __construct(
        private StoreNotificationRepository $storeNotificationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordStoreNotificationOutcome $message): void
    {
        $this->storeNotificationRepository
            ->find($message->store, $message->notificationId)
            ?->finish($message->outcome, $this->clock->now());
    }
}
