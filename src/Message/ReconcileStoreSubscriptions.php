<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * The store reconcile (H §12.7, daily - hourly in the first weeks): reads again the store subscriptions whose state may
 * have moved without a notification reaching us, catches up on Apple's notification history, and warns about what a
 * person has to look at (H §12.8). Outside any transaction - every read calls a store; each record is its own message.
 * The handler returns a StoreReconcileReport.
 */
readonly final class ReconcileStoreSubscriptions implements HandledOutsideTransaction
{
    public function __construct(
        /** How far back Apple's notification history is read - a daily run with a day of overlap by default */
        public int $historyHours = 48,
    ) {
    }
}
