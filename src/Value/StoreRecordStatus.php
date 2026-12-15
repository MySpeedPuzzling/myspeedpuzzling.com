<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What recording a store subscription's fresh state did - the attach answer to the app (H §15.3 step 4) and the
 * notification outcome.
 */
enum StoreRecordStatus: string
{
    /** The subscription gives the player membership now */
    case Active = 'active';
    /** Recorded, no access yet (Ask to Buy, SCA, a slow card) */
    case Pending = 'pending';
    /** Recorded, gives no access (expired, refunded, billing retry, a refused sandbox purchase) */
    case Inactive = 'inactive';
    /** It belongs to another MySpeedPuzzling account (or to a deleted one) */
    case OtherAccount = 'other_account';
    /** The player's Stripe subscription is alive - this one does not write the membership (H §13.2) */
    case StripeAlive = 'stripe_alive';
    /** Another store subscription of the player is alive */
    case OtherStoreAlive = 'other_store_alive';
    /** A discounted product, but the player has no voucher of that discount - no membership (StoreDiscountAuthorization) */
    case DiscountNotAllowed = 'discount_not_allowed';
    /** No player matches the purchase */
    case UnknownAccount = 'unknown_account';
    /** The row's player deleted the account */
    case DeletedPlayer = 'deleted_player';

    public function notificationOutcome(): StoreNotificationOutcome
    {
        return match ($this) {
            self::DeletedPlayer => StoreNotificationOutcome::IgnoredDeletedPlayer,
            default => StoreNotificationOutcome::Synced,
        };
    }
}
