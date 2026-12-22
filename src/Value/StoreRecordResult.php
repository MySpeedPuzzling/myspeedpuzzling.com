<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The committed result of RecordStoreSubscriptionState - what SyncStoreSubscriptionHandler acts on after the commit.
 */
final readonly class StoreRecordResult
{
    public function __construct(
        public StoreRecordStatus $status,
        public string $storeSubscriptionId,
        public null|string $playerId,
        /** The token now on the ledger row (null: the store has none - Apple Set App Account Token may write it) */
        public null|string $accountToken,
        /** The player's own token - what Set App Account Token writes when the player attached a token-less purchase */
        public null|string $playerAccountToken = null,
        /** The writer moved away from an ended store chain: Stripe re-projects its subscription (dispatched after commit) */
        public null|string $handOverToStripeSubscriptionId = null,
        /** Google: acknowledge the purchase now (mapped, alive, accepted, no conflict) */
        public bool $shouldAcknowledge = false,
        /** Google: revoke with a full refund now - bought next to a living Stripe subscription (H §12.6), or at a discount without its voucher */
        public bool $shouldRevokeAndRefund = false,
        /** Apple: an admin moved the row to this player - write their token onto the purchase (Set App Account Token) */
        public bool $assignedByAdmin = false,
        /** The player has just become a member through this store (its free trial included) - never a renewal or a plan change */
        public bool $membershipStarted = false,
    ) {
    }
}
