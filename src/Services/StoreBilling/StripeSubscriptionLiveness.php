<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\Subscription;

/**
 * Whether a Stripe subscription still runs or Stripe still retries its invoice - asked before an in-app store purchase
 * may become a membership's writer (H §13.2, one living paid subscription per player). Unlike LiveSubscriptionGuard
 * (which fails open so buying on the web keeps working) this fails CLOSED: an unanswered question throws, the store
 * sync fails and is retried - a store purchase must never be revoked or let in on a guess.
 */
readonly class StripeSubscriptionLiveness
{
    public function __construct(
        private StripeClient $stripeClient,
    ) {
    }

    /**
     * @throws StoreApiUnavailable
     */
    public function isRunning(string $stripeSubscriptionId): bool
    {
        try {
            $subscription = $this->stripeClient->subscriptions->retrieve($stripeSubscriptionId);
        } catch (ApiErrorException $e) {
            throw new StoreApiUnavailable('Could not ask Stripe whether the subscription runs', previous: $e);
        }

        return in_array($subscription->status, [
            Subscription::STATUS_ACTIVE,
            Subscription::STATUS_TRIALING,
            Subscription::STATUS_PAST_DUE,
        ], true);
    }
}
