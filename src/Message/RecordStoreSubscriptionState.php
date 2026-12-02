<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\RequiresFreshEntityManagerState;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSnapshot;

/**
 * The write of a store sync (H §12.4): the ledger upsert, the mapping to a player (§12.5), the writer decision and the
 * projection onto the membership row (§11.2, §13.2) - in its own transaction, under the subscription's lock and the
 * membership row's lock. Dispatched by SyncStoreSubscriptionHandler right after the store API read; the handler returns
 * a StoreRecordResult.
 */
readonly final class RecordStoreSubscriptionState implements SerializedByLock, RequiresFreshEntityManagerState
{
    public function __construct(
        public StoreSnapshot $snapshot,
        /** The signed-in player who posted the purchase from the app (attach / restore) - null for notifications */
        public null|string $claimingPlayerId = null,
        /** Stripe said the player's subscription runs or retries (StripeSubscriptionLiveness, asked before) */
        public bool $stripeRunning = false,
        /** Google: the revocation notification's event time */
        public null|DateTimeImmutable $revokedAt = null,
        public null|DateTimeImmutable $eventSignedAt = null,
        /** An admin's "Assign to player" (H §14): the row moves to this player whoever had it */
        public null|string $assignToPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return self::lockKeyOf($this->snapshot->store, $this->snapshot->storeKey);
    }

    /**
     * Shared with SyncStoreSubscription: read and record of one subscription under one key (review S8)
     */
    public static function lockKeyOf(StoreKind $store, string $storeKey): string
    {
        return 'store-subscription-' . $store->value . '-' . $storeKey;
    }
}
