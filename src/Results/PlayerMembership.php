<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\BillingSource;
use SpeedPuzzling\Web\Value\LifetimeMembership;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

readonly final class PlayerMembership
{
    public function __construct(
        public null|string $stripeSubscriptionId,
        public null|DateTimeImmutable $endsAt,
        public null|DateTimeImmutable $billingPeriodEndsAt,
        public null|DateTimeImmutable $grantedUntil,
        /** Percentage discount from a voucher, currently on the Stripe subscription */
        public null|int $discountPercent = null,
        public null|string $discountVoucherCode = null,
        /** End of the free trial (docs/features/free-trial/README.md) - kept after it ran out */
        public null|DateTimeImmutable $trialEndsAt = null,
        /** The regular Stripe plan the subscription is on - null for every other price (early adopter, …) */
        public null|MembershipPlan $plan = null,
        /** A switch booked on the subscription (to the monthly plan at the end of the paid year) */
        public null|MembershipPlan $scheduledPlan = null,
        public null|DateTimeImmutable $scheduledPlanChangeAt = null,
        /** Who writes the subscription columns: Stripe or an in-app store (H §10.4) - picks the page's and e-mails' texts */
        public BillingSource $billingSource = BillingSource::None,
        /** The state of the in-app store subscription that writes the membership, when one does */
        public null|StoreSubscriptionState $storeSubscriptionState = null,
        /** The player ever had access through an in-app store subscription */
        public bool $hadStoreSubscription = false,
    ) {
    }

    /**
     * An in-app store subscription bills the membership and is still paid for, retried or pending - a Stripe checkout
     * must be refused (H §13.1), the web shows "billed by the App Store / Google Play".
     */
    public function hasLivingStoreSubscription(): bool
    {
        return $this->billingSource->isStore()
            && $this->storeSubscriptionState !== null
            && $this->storeSubscriptionState->blocksOtherPurchase();
    }

    /**
     * The in-app store that bills the membership, null for Stripe or nothing
     */
    public function billingStore(): null|StoreKind
    {
        return match ($this->billingSource) {
            BillingSource::AppStore => StoreKind::AppStore,
            BillingSource::GooglePlay => StoreKind::GooglePlay,
            default => null,
        };
    }

    /**
     * The plan this member may switch to, as far as our copy of the subscription knows - decides whether the
     * membership page offers it. MembershipPlanSwitching checks the live subscription again before Stripe is asked.
     */
    public function planSwitchTarget(DateTimeImmutable $now): null|MembershipPlan
    {
        if (
            $this->plan === null
            // Any booked change, even to a price that is no plan here
            || $this->scheduledPlanChangeAt !== null
            || $this->stripeSubscriptionId === null
            // An in-app store subscription writes the columns - plans change in the store (H §13.1)
            || $this->billingSource->isStore()
            || $this->endsAt !== null
            || $this->billingPeriodEndsAt === null
            // Days of a trial or a voucher run on the subscription - prorating them is no switch anybody expects
            || $this->hasActiveGrant($now)
        ) {
            return null;
        }

        return $this->plan->switchTarget();
    }

    /**
     * The free trial is what the membership runs on right now. A player who subscribes during the trial
     * is a subscriber from then on - the remaining days become a Stripe trial of that subscription.
     */
    public function isInFreeTrial(DateTimeImmutable $now): bool
    {
        return $this->trialEndsAt !== null
            && $this->trialEndsAt > $now
            && $this->billingPeriodEndsAt === null;
    }

    public function freeTrialDaysLeft(DateTimeImmutable $now): int
    {
        if ($this->trialEndsAt === null || $this->trialEndsAt <= $now) {
            return 0;
        }

        return (int) ceil(($this->trialEndsAt->getTimestamp() - $now->getTimestamp()) / 86400);
    }

    /**
     * Checkout turns whole remaining days into a Stripe trial (MembershipManagement) - with less than
     * a day left there is nothing to carry over and the first payment is taken right away.
     */
    public function keepsFreeTrialDaysOnSubscribe(DateTimeImmutable $now): bool
    {
        return $this->grantedUntil !== null && $now->diff($this->grantedUntil)->days > 0 && $this->grantedUntil > $now;
    }

    /**
     * Tried membership for free, never anything else, and it is over.
     */
    public function isEndedFreeTrialOnly(DateTimeImmutable $now): bool
    {
        return $this->trialEndsAt !== null
            && $this->stripeSubscriptionId === null
            && $this->hadStoreSubscription === false
            && $this->isActive($now) === false;
    }

    public function isActive(DateTimeImmutable $now): bool
    {
        if ($this->endsAt === null && $this->billingPeriodEndsAt !== null) {
            return true;
        }

        if ($this->endsAt !== null && $this->endsAt > $now) {
            return true;
        }

        return $this->grantedUntil !== null && $this->grantedUntil > $now;
    }

    public function hasActiveGrant(DateTimeImmutable $now): bool
    {
        return $this->grantedUntil !== null && $this->grantedUntil > $now;
    }

    /**
     * The last day of a membership that does not renew - whichever of a cancelled subscription's
     * paid period and a free grant (e.g. from a voucher) reaches further.
     */
    public function activeUntil(DateTimeImmutable $now): null|DateTimeImmutable
    {
        $endsAt = $this->endsAt !== null && $this->endsAt > $now ? $this->endsAt : null;
        $grantedUntil = $this->hasActiveGrant($now) ? $this->grantedUntil : null;

        if ($endsAt === null || $grantedUntil === null) {
            return $endsAt ?? $grantedUntil;
        }

        return max($endsAt, $grantedUntil);
    }

    public function hasLifetimeGrant(): bool
    {
        return LifetimeMembership::isLifetime($this->grantedUntil);
    }

    /**
     * @param array{
     *     stripe_subscription_id: null|string,
     *     ends_at: null|string,
     *     billing_period_ends_at: null|string,
     *     granted_until: null|string,
     *     trial_ends_at?: null|string,
     *     discount_percent: null|int,
     *     discount_voucher_code: null|string,
     *     stripe_price_lookup_key?: null|string,
     *     scheduled_price_lookup_key?: null|string,
     *     scheduled_price_change_at?: null|string,
     *     store?: null|string,
     *     store_state?: null|string,
     *     had_store_subscription?: null|bool|int|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $endsAt = null;
        if ($row['ends_at'] !== null) {
            $endsAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row['ends_at']);
            assert($endsAt instanceof DateTimeImmutable);
        }

        $billingPeriodEndsAt = null;
        if ($row['billing_period_ends_at'] !== null) {
            $billingPeriodEndsAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row['billing_period_ends_at']);
            assert($billingPeriodEndsAt instanceof DateTimeImmutable);
        }

        $grantedUntil = null;
        if ($row['granted_until'] !== null) {
            $grantedUntil = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row['granted_until']);
            assert($grantedUntil instanceof DateTimeImmutable);
        }

        $trialEndsAt = null;
        if (($row['trial_ends_at'] ?? null) !== null) {
            $trialEndsAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row['trial_ends_at']);
            assert($trialEndsAt instanceof DateTimeImmutable);
        }

        $scheduledPlanChangeAt = null;
        if (($row['scheduled_price_change_at'] ?? null) !== null) {
            $scheduledPlanChangeAt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $row['scheduled_price_change_at']);
            assert($scheduledPlanChangeAt instanceof DateTimeImmutable);
        }

        $store = StoreKind::tryFrom($row['store'] ?? '');
        $billingSource = match (true) {
            $store !== null => $store->billingSource(),
            $row['stripe_subscription_id'] !== null => BillingSource::Stripe,
            default => BillingSource::None,
        };

        return new self(
            stripeSubscriptionId: $row['stripe_subscription_id'],
            endsAt: $endsAt,
            billingPeriodEndsAt: $billingPeriodEndsAt,
            grantedUntil: $grantedUntil,
            discountPercent: $row['discount_percent'],
            discountVoucherCode: $row['discount_voucher_code'],
            trialEndsAt: $trialEndsAt,
            plan: MembershipPlan::fromLookupKey($row['stripe_price_lookup_key'] ?? null),
            scheduledPlan: $scheduledPlanChangeAt !== null ? MembershipPlan::fromLookupKey($row['scheduled_price_lookup_key'] ?? null) : null,
            scheduledPlanChangeAt: $scheduledPlanChangeAt,
            billingSource: $billingSource,
            storeSubscriptionState: StoreSubscriptionState::tryFrom($row['store_state'] ?? ''),
            hadStoreSubscription: in_array($row['had_store_subscription'] ?? false, [true, 1, '1', 't'], true),
        );
    }
}
