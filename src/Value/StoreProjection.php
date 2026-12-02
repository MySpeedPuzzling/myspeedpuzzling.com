<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\StoreSubscription;

/**
 * What a store subscription means for the membership columns it writes (H §11.2) - a pure function of the ledger row,
 * never of "now", so re-running a sync changes nothing. `granted_until` is never part of it.
 */
final readonly class StoreProjection
{
    private function __construct(
        public bool $hasAccess,
        /** Billing retry / pause: the membership keeps its billing period end (H §11.2 "unchanged") */
        public bool $keepsBillingPeriod,
        public null|DateTimeImmutable $billingPeriodEndsAt,
        public null|DateTimeImmutable $endsAt,
        /** The paid period's end - a renewal moves it */
        public null|DateTimeImmutable $periodEndsAt,
        /** Auto-renew switched off, or the subscription ended - the membership's "cancelled" notice (H §11.2 events) */
        public bool $announcesCancellation,
        /**
         * A paid period moved on - only in `active`: Google moves expiryTime forward during the grace period (row G9),
         * which is a failed payment, not a renewal (H §11.2's table would announce it - deviation, STATUS.md)
         */
        public bool $countsAsPaidPeriod = false,
    ) {
    }

    public static function of(StoreSubscription $subscription, bool $acceptSandbox): self
    {
        $expiresAt = $subscription->expiresAt;
        $clampedEnd = self::clampedEnd($subscription);

        // A sandbox purchase on a server that refuses them (V1-PLAN §5.2), Family Sharing: no access, whatever the store says
        if ($subscription->state->grantsAccess() && $subscription->grantsAccess($acceptSandbox) === false) {
            $end = self::earliest($expiresAt, $subscription->lastSyncedAt);

            return new self(false, false, null, $end, $expiresAt, true);
        }

        return match ($subscription->state) {
            StoreSubscriptionState::Active => $subscription->autoRenew
                ? new self(true, false, $expiresAt, null, $expiresAt, false, true)
                : new self(true, false, null, $expiresAt, $expiresAt, true, true),
            // Apple: the grace period's own end; Google moves expiryTime to the end of grace (row G9)
            StoreSubscriptionState::Grace => new self(true, false, $subscription->graceExpiresAt ?? $expiresAt, null, $expiresAt, false),
            StoreSubscriptionState::BillingRetry,
            StoreSubscriptionState::Paused => new self(false, true, null, $clampedEnd, $expiresAt, false),
            StoreSubscriptionState::Revoked => new self(false, false, null, self::earliest(self::earliest($subscription->revokedAt, $expiresAt), $subscription->endedSeenAt), $expiresAt, true),
            StoreSubscriptionState::Expired,
            StoreSubscriptionState::Replaced,
            StoreSubscriptionState::Pending => new self(false, false, null, $clampedEnd, $expiresAt, true),
        };
    }

    /**
     * min(max(expires_at, grace_expires_at), ended_seen_at): no source says Google moves expiryTime back on a revocation
     * or a chargeback, so the first sync that saw the row without access caps it (H §11.2).
     */
    private static function clampedEnd(StoreSubscription $subscription): null|DateTimeImmutable
    {
        $paidUntil = self::latest($subscription->expiresAt, $subscription->graceExpiresAt);

        return self::earliest($paidUntil, $subscription->endedSeenAt);
    }

    private static function earliest(null|DateTimeImmutable $a, null|DateTimeImmutable $b): null|DateTimeImmutable
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return min($a, $b);
    }

    private static function latest(null|DateTimeImmutable $a, null|DateTimeImmutable $b): null|DateTimeImmutable
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        return max($a, $b);
    }
}
