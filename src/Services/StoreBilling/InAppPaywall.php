<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Results\PlayerMembership;
use SpeedPuzzling\Web\Value\BillingSource;

/**
 * Whether the membership page in an app that carries the `store-subscription` component sells (H §16.1 step 2,
 * §13.2): one living paid subscription per player, so the paywall is only for a player with nothing alive - no
 * lifetime grant, no store subscription that is paid, retried or pending, no Stripe subscription that runs or whose
 * invoice Stripe still retries. Days of a web trial or a voucher are no subscription: the paywall says a purchase is
 * billed from today (H §13.2 last row).
 *
 * The Stripe question fails closed - an Apple purchase next to a living Stripe subscription cannot be refunded by us.
 */
readonly class InAppPaywall
{
    public function __construct(
        private StripeSubscriptionLiveness $stripeSubscriptionLiveness,
        private LoggerInterface $logger,
    ) {
    }

    public function offersTo(null|PlayerMembership $membership, DateTimeImmutable $now): bool
    {
        if ($membership === null) {
            return true;
        }

        if ($membership->hasLifetimeGrant() || $membership->hasLivingStoreSubscription()) {
            return false;
        }

        if ($membership->isActive($now)) {
            return self::isActiveOnlyThroughGrant($membership, $now);
        }

        if ($membership->billingSource === BillingSource::Stripe && $membership->stripeSubscriptionId !== null) {
            try {
                return $this->stripeSubscriptionLiveness->isRunning($membership->stripeSubscriptionId) === false;
            } catch (StoreApiUnavailable $exception) {
                $this->logger->info('Could not ask Stripe before showing the in-app paywall - showing the status', ['exception' => $exception]);

                return false;
            }
        }

        return true;
    }

    /**
     * Free days (a web trial, a voucher, an admin grant) and no subscription that bills
     */
    public static function isActiveOnlyThroughGrant(PlayerMembership $membership, DateTimeImmutable $now): bool
    {
        $subscriptionRuns = ($membership->endsAt === null && $membership->billingPeriodEndsAt !== null)
            || ($membership->endsAt !== null && $membership->endsAt > $now);

        return $subscriptionRuns === false && $membership->hasActiveGrant($now) && $membership->hasLifetimeGrant() === false;
    }
}
