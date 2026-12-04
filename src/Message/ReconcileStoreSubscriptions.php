<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Value\StoreKind;

/**
 * The store reconcile (H §12.7, daily - hourly in the first weeks): reads again the store subscriptions whose state may
 * have moved without a notification reaching us, catches up on Apple's notification history, and warns about what a
 * person has to look at (H §12.8). Outside any transaction - every read calls a store; each record is its own message.
 * The handler returns a StoreReconcileReport.
 *
 * `stores` limits the run to some stores (billing-runbook.md "Cron"): Google Play can be reconciled while the App Store
 * is still paused (Apple's production API refuses the key until the app is live) - its rows, its warnings and Apple's
 * notification history are left alone then.
 */
readonly final class ReconcileStoreSubscriptions implements HandledOutsideTransaction
{
    /** @var list<StoreKind> */
    public array $stores;

    /**
     * @param list<StoreKind> $stores empty = every store
     */
    public function __construct(
        /** How far back Apple's notification history is read - a daily run with a day of overlap by default */
        public int $historyHours = 48,
        array $stores = [],
    ) {
        // In the enum's order, each once
        $this->stores = array_values(array_filter(
            StoreKind::cases(),
            static fn (StoreKind $store): bool => $stores === [] || in_array($store, $stores, true),
        ));
    }

    public function includes(StoreKind $store): bool
    {
        return in_array($store, $this->stores, true);
    }
}
