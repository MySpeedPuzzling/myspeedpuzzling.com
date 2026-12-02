<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\RequiresFreshEntityManagerState;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;

/**
 * Books a store notification before it is processed - the handler returns a StoreNotificationRegistration.
 */
readonly final class RegisterStoreNotification implements SerializedByLock, RequiresFreshEntityManagerState
{
    public function __construct(
        public StoreKind $store,
        public string $notificationId,
        public string $type,
        public null|string $subtype,
        public null|StoreEnvironment $environment,
        public null|string $storeKey,
        public null|DateTimeImmutable $signedAt,
    ) {
    }

    public function lockKey(): string
    {
        return 'store-notification-' . $this->store->value . '-' . $this->notificationId;
    }
}
