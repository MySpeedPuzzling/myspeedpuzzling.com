<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\RequiresFreshEntityManagerState;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\StoreSnapshot;

/**
 * Review B1, the first step of a record (SyncStoreSubscriptionHandler): an existing ledger row whose fresh store answer
 * carries ANOTHER living player's account token - or that an admin assigns - moves to that player, and the previous
 * owner's membership loses it as its writer. Its own transaction, committed before RecordStoreSubscriptionState
 * projects the new owner: one membership row may name a store subscription (unique), and the previous owner's row must
 * have let go of it before the new owner's row takes it. The handler returns whether the row moved.
 */
readonly final class MoveStoreSubscriptionToNewOwner implements SerializedByLock, RequiresFreshEntityManagerState
{
    public function __construct(
        public StoreSnapshot $snapshot,
        /** An admin's "Assign to player" (H §14) */
        public null|string $assignToPlayerId = null,
    ) {
    }

    public function lockKey(): string
    {
        return RecordStoreSubscriptionState::lockKeyOf($this->snapshot->store, $this->snapshot->storeKey);
    }
}
