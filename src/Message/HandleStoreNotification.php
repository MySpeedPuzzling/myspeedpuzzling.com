<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreNotification;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreNotificationActions;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreNotificationAction;

/**
 * A verified store notification (H §12.4): registered once (idempotency), then - when its type calls for it - the
 * subscription it names is synced from the store API, and the outcome is recorded. Outside any transaction (the sync
 * calls the store). Throws a StoreBillingRetryLater when the store should deliver it again.
 */
readonly final class HandleStoreNotification implements HandledOutsideTransaction
{
    public function __construct(
        public StoreKind $store,
        public string $notificationId,
        public string $type,
        public null|string $subtype,
        public StoreNotificationAction $action,
        public null|StoreEnvironment $environment = null,
        public null|string $storeKey = null,
        public null|DateTimeImmutable $signedAt = null,
        /** Google: a revocation's event time (SUBSCRIPTION_REVOKED, voided purchase) */
        public null|DateTimeImmutable $revokedAt = null,
    ) {
    }

    /**
     * A verified App Store notification - from the webhook or from Apple's notification history (the reconcile)
     */
    public static function fromAppStore(AppStoreNotification $notification): self
    {
        $transaction = $notification->transaction;

        return new self(
            store: StoreKind::AppStore,
            notificationId: $notification->notificationId,
            type: $notification->type,
            subtype: $notification->subtype,
            action: AppStoreNotificationActions::for($notification->type, $transaction !== null),
            environment: $notification->environment,
            storeKey: $transaction?->originalTransactionId,
            signedAt: $notification->signedAt,
        );
    }
}
