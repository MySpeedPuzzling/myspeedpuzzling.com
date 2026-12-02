<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Our state of one store subscription chain, mapped from the store's live answer (H §11.1).
 */
enum StoreSubscriptionState: string
{
    /** Ask to Buy, SCA, a slow card - no money yet, no access */
    case Pending = 'pending';
    /** Paid period running (also with auto-renew off, until it ends) */
    case Active = 'active';
    /** Renewal failed, the store's grace period keeps access */
    case Grace = 'grace';
    /** Renewal failed, the store still retries - no access (Apple billing retry, Google account hold) */
    case BillingRetry = 'billing_retry';
    case Paused = 'paused';
    case Expired = 'expired';
    /** Refunded or charged back */
    case Revoked = 'revoked';
    /** Google: superseded by a newer purchase token (plan change, resubscribe) */
    case Replaced = 'replaced';

    public function grantsAccess(): bool
    {
        return $this === self::Active || $this === self::Grace;
    }

    /**
     * A subscription the player still pays for or that the store still tries to charge - the source of a membership
     * that must not get a second writer (H §13.2 "writer handover").
     */
    public function isAliveSource(): bool
    {
        return $this === self::Active || $this === self::Grace || $this === self::BillingRetry;
    }

    /**
     * Blocks a new Stripe checkout (H §13.1): alive, or a purchase that may still complete.
     */
    public function blocksOtherPurchase(): bool
    {
        return $this->isAliveSource() || $this === self::Pending;
    }

    /**
     * Ended for good - the writer may hand over to another living source.
     */
    public function isEnded(): bool
    {
        return $this === self::Expired || $this === self::Revoked || $this === self::Replaced;
    }
}
