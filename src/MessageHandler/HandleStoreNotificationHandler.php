<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Exceptions\StoreBillingRetryLater;
use SpeedPuzzling\Web\Exceptions\StoreNotificationInFlight;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use SpeedPuzzling\Web\Message\HandleStoreNotification;
use SpeedPuzzling\Web\Message\RecordStoreNotificationOutcome;
use SpeedPuzzling\Web\Message\RegisterStoreNotification;
use SpeedPuzzling\Web\Message\SyncStoreSubscription;
use SpeedPuzzling\Web\Value\StoreNotificationAction;
use SpeedPuzzling\Web\Value\StoreNotificationOutcome;
use SpeedPuzzling\Web\Value\StoreNotificationRegistration;
use SpeedPuzzling\Web\Value\StoreRecordResult;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * H §12.4: register (idempotency) → sync the subscription it names from the store API → record the outcome. Every step
 * is a message of its own, so a failed sync still commits the `failed` outcome, and the store gets a retryable answer.
 *
 * @throws StoreBillingRetryLater the store should deliver the notification again
 */
#[AsMessageHandler]
readonly final class HandleStoreNotificationHandler
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(HandleStoreNotification $message): void
    {
        $registration = $this->messageBus->dispatch(new RegisterStoreNotification(
            $message->store,
            $message->notificationId,
            $message->type,
            $message->subtype,
            $message->environment,
            $message->storeKey,
            $message->signedAt,
        ))->last(HandledStamp::class)?->getResult();

        if ($registration === StoreNotificationRegistration::AlreadyDone) {
            return;
        }

        if ($registration === StoreNotificationRegistration::InFlight) {
            throw new StoreNotificationInFlight('The notification is being processed right now');
        }

        $context = [
            'store' => $message->store->value,
            'notification_type' => $message->type,
            'notification_subtype' => $message->subtype,
            'environment' => $message->environment?->value,
            // Not the token itself in Loki / Sentry (review N12): a short hash finds the row in support
            'store_key_hash' => $message->storeKey !== null ? substr(hash('sha256', $message->storeKey), 0, 12) : null,
        ];

        if ($message->action->warns()) {
            $this->logger->warning('Store notification needs a person to look at it', $context);
        }

        if ($message->action->syncs() === false || $message->storeKey === null) {
            if ($message->action->warns() === false) {
                $this->logger->info('Store notification needs no sync', $context);
            }

            $this->finish($message, $message->action === StoreNotificationAction::Test ? StoreNotificationOutcome::Test : StoreNotificationOutcome::IgnoredUnknown);

            return;
        }

        try {
            $result = $this->messageBus->dispatch(new SyncStoreSubscription(
                store: $message->store,
                storeKey: $message->storeKey,
                environmentHint: $message->environment,
                revokedAt: $message->revokedAt,
                eventSignedAt: $message->signedAt,
            ))->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $exception) {
            // The store does not know the purchase for good (a chargeback long after a Google token expired): final,
            // answered 2xx - never a week of redeliveries and a warning each (review S2)
            if ($exception->getWrappedExceptions(StorePurchaseGone::class, recursive: true) !== []) {
                $this->logger->info('Store notification names a purchase the store no longer knows', [...$context, 'exception' => $exception]);
                $this->finish($message, StoreNotificationOutcome::IgnoredUnknown);

                return;
            }

            $this->finish($message, StoreNotificationOutcome::Failed);

            $retryable = $exception->getWrappedExceptions(StoreApiUnavailable::class, recursive: true);

            if ($retryable !== []) {
                $this->logger->warning('Store API failed while handling a store notification - the store will deliver it again', [
                    ...$context,
                    'exception' => $exception,
                ]);

                throw array_values($retryable)[0];
            }

            throw $exception;
        }

        assert($result instanceof StoreRecordResult);
        $this->finish($message, $result->status->notificationOutcome());
    }

    private function finish(HandleStoreNotification $message, StoreNotificationOutcome $outcome): void
    {
        $this->messageBus->dispatch(new RecordStoreNotificationOutcome($message->store, $message->notificationId, $outcome));
    }
}
