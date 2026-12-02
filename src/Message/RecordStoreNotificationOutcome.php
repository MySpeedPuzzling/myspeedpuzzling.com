<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\RequiresFreshEntityManagerState;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreNotificationOutcome;

/**
 * Its own transaction on purpose: a `failed` outcome must be committed even though the sync that failed wrote nothing.
 */
readonly final class RecordStoreNotificationOutcome implements RequiresFreshEntityManagerState
{
    public function __construct(
        public StoreKind $store,
        public string $notificationId,
        public StoreNotificationOutcome $outcome,
    ) {
    }
}
