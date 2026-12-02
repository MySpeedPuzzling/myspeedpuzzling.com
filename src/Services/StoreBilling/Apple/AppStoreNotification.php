<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\StoreEnvironment;

/**
 * A verified App Store Server Notification V2 (only what the receiver needs - the state comes from the API read).
 */
final readonly class AppStoreNotification
{
    public function __construct(
        public string $notificationId,
        public string $type,
        public null|string $subtype,
        public StoreEnvironment $environment,
        public null|DateTimeImmutable $signedAt,
        public null|AppStoreTransaction $transaction,
    ) {
    }
}
