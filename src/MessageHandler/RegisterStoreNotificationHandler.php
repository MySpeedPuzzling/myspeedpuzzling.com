<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StoreNotification;
use SpeedPuzzling\Web\Message\RegisterStoreNotification;
use SpeedPuzzling\Web\Repository\StoreNotificationRepository;
use SpeedPuzzling\Web\Value\StoreNotificationRegistration;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Idempotency of store notifications (H §12.4): unique (store, notification id) plus the per-notification message
 * lock. A delivery whose earlier processing failed, or crashed and left no outcome for PROCESSING_TIMEOUT_SECONDS, is
 * processed again; one being processed right now is answered "later" (H leaves that case open - a retryable answer
 * lets the store deliver it again).
 */
#[AsMessageHandler]
readonly final class RegisterStoreNotificationHandler
{
    public function __construct(
        private StoreNotificationRepository $storeNotificationRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RegisterStoreNotification $message): StoreNotificationRegistration
    {
        $now = $this->clock->now();
        $notification = $this->storeNotificationRepository->find($message->store, $message->notificationId);

        if ($notification === null) {
            $this->storeNotificationRepository->save(new StoreNotification(
                Uuid::uuid7(),
                $message->store,
                $message->notificationId,
                mb_substr($message->type, 0, 48),
                $message->subtype !== null ? mb_substr($message->subtype, 0, 48) : null,
                $message->environment,
                $message->storeKey,
                $message->signedAt,
                $now,
            ));

            return StoreNotificationRegistration::Process;
        }

        if ($notification->isDone()) {
            return StoreNotificationRegistration::AlreadyDone;
        }

        if ($notification->isInFlight($now)) {
            return StoreNotificationRegistration::InFlight;
        }

        $notification->restartProcessing($now);

        return StoreNotificationRegistration::Process;
    }
}
