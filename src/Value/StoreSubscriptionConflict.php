<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a store subscription is not (or not only) what it seems - admin visibility (H §10.2, §14).
 */
enum StoreSubscriptionConflict: string
{
    /** Bought while the player's Stripe subscription was alive - not the writer while Stripe lives */
    case StripeAlive = 'stripe_alive';
    /** A different MySpeedPuzzling account tried to attach it */
    case OtherAccount = 'other_account';
    /** No player matches its account token */
    case UnknownAccount = 'unknown_account';
    /** Bought while another store subscription of the player was alive (App Store + Google Play) - not in H */
    case OtherStoreAlive = 'other_store_alive';
    /** A discounted product bought by a player without a voucher of that discount - never gives membership */
    case DiscountNotAllowed = 'discount_not_allowed';
}
