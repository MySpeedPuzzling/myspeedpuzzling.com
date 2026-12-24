<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\MembershipNoticeKind;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\StoreSubscriptionState;

/**
 * The one notice above the membership page, on the web and in the apps (DESIGN.md "The One Notice Rule"). When two are
 * true, the more important one stands there and the other one once it is solved.
 */
readonly final class MembershipNotice
{
    private function __construct(
        public MembershipNoticeKind $kind,
        /** The store it is about - null in an app of another store, which may not name it (App Store 2.3.10) */
        public null|StoreKind $store,
    ) {
    }

    /**
     * @param list<StoreSubscriptionNotice> $subscriptions
     * @param null|StoreKind $appStore the store of the app that shows the page, null on the web
     */
    public static function choose(array $subscriptions, null|PlayerMembership $membership, null|StoreKind $appStore): null|self
    {
        $found = [];
        $billingStore = $membership?->billingStore();

        if (
            $membership !== null
            && $billingStore !== null
            && $membership->hasLifetimeGrant() === false
            && in_array($membership->storeSubscriptionState, [StoreSubscriptionState::Grace, StoreSubscriptionState::BillingRetry], true)
            // Another store's trouble cannot be solved in this app, and it may not be named
            && ($appStore === null || $appStore === $billingStore)
        ) {
            $found[] = new self(MembershipNoticeKind::PaymentProblem, $billingStore);
        }

        foreach ($subscriptions as $subscription) {
            $store = $appStore === null || $appStore === $subscription->store ? $subscription->store : null;

            if ($subscription->pending) {
                $found[] = new self(MembershipNoticeKind::PurchasePending, $store);
            } elseif ($subscription->isSecondPaidSubscription()) {
                $found[] = new self(MembershipNoticeKind::SecondSubscription, $store);
            } elseif ($subscription->isDiscountNotAllowed() && $store !== null) {
                $found[] = new self(MembershipNoticeKind::DiscountNotAllowed, $store);
            }
        }

        foreach (MembershipNoticeKind::cases() as $kind) {
            foreach ($found as $notice) {
                if ($notice->kind === $kind) {
                    return $notice;
                }
            }
        }

        return null;
    }

    /**
     * The web's button to the store's own subscriptions - nothing to do there while a purchase waits for approval
     */
    public function leadsToStore(): bool
    {
        return $this->store !== null
            && $this->kind !== MembershipNoticeKind::PurchasePending;
    }
}
