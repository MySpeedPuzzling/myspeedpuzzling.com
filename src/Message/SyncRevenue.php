<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Bring the revenue ledger up to date (docs/features/revenue.md): exchange rates, Stripe subscriptions and payments,
 * store payments. Only reads (Stripe API, the Czech National Bank) - the writes are RecordExchangeRates,
 * RecordStripeSubscriptions and RecordRevenuePayments, dispatched as it goes. Queued (`async`) by the Stripe webhook and
 * the store sync, run by the cron every 10 minutes, `--full` once for the whole history. Never SerializedByLock: the
 * lock is taken at the dispatch too, so a Stripe webhook would wait for a running sync (minutes for --full) before it
 * could even queue its own. Two syncs may overlap - their writes take turns and are idempotent.
 */
readonly final class SyncRevenue implements HandledOutsideTransaction
{
    public function __construct(
        /** From Stripe's very first payment, not only since the newest one we have */
        public bool $full = false,
        /** A webhook's sync: this subscription instead of the whole list of them ('' = no subscription at all) */
        public null|string $onlyStripeSubscriptionId = null,
        /** Read Stripe (subscriptions + payments) */
        public bool $stripe = true,
        /** Read the store subscriptions' payments */
        public bool $store = true,
    ) {
    }

    /**
     * A Stripe webhook: that subscription (or none, for a charge without one) and the payments since the newest kept -
     * never the whole list of subscriptions, never the stores (the cron does both)
     */
    public static function afterStripeEvent(null|string $subscriptionId): self
    {
        return new self(onlyStripeSubscriptionId: $subscriptionId ?? '', store: false);
    }

    /**
     * A store subscription changed: its payments only, Stripe is not asked
     */
    public static function afterStoreSync(): self
    {
        return new self(stripe: false);
    }
}
