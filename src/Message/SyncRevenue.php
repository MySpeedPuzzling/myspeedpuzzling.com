<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * Bring the revenue ledger up to date (docs/features/revenue.md): exchange rates, Stripe subscriptions and payments,
 * store payments. Only reads (Stripe API, the Czech National Bank) - the writes are RecordExchangeRates,
 * RecordStripeSubscriptions and RecordRevenuePayments, dispatched as it goes. Queued (`async`) by the Stripe webhook and
 * the store sync, run by the cron every 10 minutes, `--full` once for the whole history. One at a time.
 */
readonly final class SyncRevenue implements HandledOutsideTransaction, SerializedByLock
{
    public function __construct(
        /** From Stripe's very first payment, not only since the newest one we have */
        public bool $full = false,
        /** A webhook's sync: this subscription instead of the whole list of them */
        public null|string $onlyStripeSubscriptionId = null,
    ) {
    }

    public function lockKey(): string
    {
        return 'revenue-sync';
    }
}
