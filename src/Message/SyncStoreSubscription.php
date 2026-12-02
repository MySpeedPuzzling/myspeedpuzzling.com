<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use SpeedPuzzling\Web\Value\StoreKind;

/**
 * Re-reads one store subscription from the store's API and records it (H §12.4) - triggered by a store notification, by
 * the app's attach / restore request, or by an admin. Outside any transaction: the store call takes up to seconds; the
 * write is RecordStoreSubscriptionState. The handler returns the StoreRecordResult.
 *
 * Read and record are one step per subscription (review S8): the lock RecordStoreSubscriptionState takes is taken here
 * already, around the store read - so two overlapping syncs can never record an older read over a newer one. It is a
 * lock (LockUntilCommittedMiddleware), not a transaction: nothing is held open in the database across the HTTP call,
 * and the nested record passes through the key this process holds.
 */
readonly final class SyncStoreSubscription implements HandledOutsideTransaction, SerializedByLock
{
    public function __construct(
        public StoreKind $store,
        /** Apple originalTransactionId (or any transaction id of the chain), Google purchase token */
        public string $storeKey,
        public null|StoreEnvironment $environmentHint = null,
        public null|string $claimingPlayerId = null,
        public null|DateTimeImmutable $revokedAt = null,
        public null|DateTimeImmutable $eventSignedAt = null,
        /** An admin's "Assign to player" (H §14) - the store is read as always, the row moves to this player */
        public null|string $assignToPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return RecordStoreSubscriptionState::lockKeyOf($this->store, $this->storeKey);
    }
}
