<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Message\UpdateMembershipSubscription;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\StoreBilling\MembershipBillingWriter;
use SpeedPuzzling\Web\Services\StoreBilling\StoreBillingSettings;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Stripe\Subscription;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Serialized per subscription by the message lock (UpdateMembershipSubscription is
 * SerializedByLock): a new subscription is announced by several webhooks and the
 * checkout-success page at once.
 *
 * One writer per membership row (docs/features/mobile-apps/research/H-billing-verification.md §10.4, §13): the row is
 * locked before anything is read from it (the in-app store records of the same player take the same row lock), and
 * while an in-app store subscription writes the columns, Stripe leaves them alone.
 */
#[AsMessageHandler]
readonly final class UpdateMembershipSubscriptionHandler
{
    public function __construct(
        private StripeClient $stripeClient,
        private MembershipRepository $membershipRepository,
        private LoggerInterface $logger,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
        private MembershipBillingWriter $billingWriter,
        private StoreBillingSettings $storeBillingSettings,
    ) {
    }

    public function __invoke(UpdateMembershipSubscription $message): void
    {
        $subscriptionId = $message->stripeSubscriptionId;
        $subscription = $this->retrieveSubscriptionWithRetry($subscriptionId);

        // Skip processing when subscription billing is paused (e.g., during voucher free period)
        // The voucher handler already set the correct membership state
        if ($subscription->pause_collection !== null) {
            $this->logger->info('Skipping membership update - subscription has active pause_collection', [
                'subscription_id' => $subscriptionId,
                'pause_behavior' => $subscription->pause_collection->behavior ?? null,
                'resumes_at' => $subscription->pause_collection->resumes_at ?? null,
            ]);

            return;
        }

        $subscriptionStatus = $subscription->status;
        $now = $this->clock->now();

        $customerId = $subscription->customer;
        assert(is_string($customerId));

        $customer = $this->retrieveCustomerWithRetry($customerId);
        $playerId = $customer->metadata->player_id ?? null;

        if (!is_string($playerId)) {
            $this->logger->critical('Stripe subscription missing playerId', [
                'stripe_subscription_id' => $subscriptionId,
            ]);

            return;
        }

        // In Stripe API v2025+, current_period_end moved from Subscription to SubscriptionItem
        $firstItem = $subscription->items->data[0] ?? null;
        assert($firstItem !== null, 'Subscription must have at least one item');

        $billingPeriodEnd = DateTimeImmutable::createFromFormat('U', (string) $firstItem->current_period_end);
        assert($billingPeriodEnd instanceof DateTimeImmutable);

        try {
            try {
                // First try to search the stripe subscription membership
                $membership = $this->membershipRepository->getByStripeSubscriptionId($subscriptionId);
                $this->membershipRepository->lockForUpdate($membership);
            } catch (MembershipNotFound) {
                // Then try to find by player - there can be free membership without stripe
                $membership = $this->membershipRepository->getByPlayerId($playerId);
                $this->membershipRepository->lockForUpdate($membership);

                // Validate that this membership doesn't belong to a different subscription
                if ($membership->stripeSubscriptionId !== null && $membership->stripeSubscriptionId !== $subscriptionId) {
                    // Check if current membership is still active
                    if ($membership->endsAt === null) {
                        // Active membership with different subscription - this is the BUG scenario
                        // Don't let old/expired subscription webhooks cancel active memberships
                        $this->logger->warning('Ignoring webhook for old subscription - player has active membership with different subscription', [
                            'webhook_subscription_id' => $subscriptionId,
                            'current_subscription_id' => $membership->stripeSubscriptionId,
                            'player_id' => $playerId,
                            'webhook_status' => $subscriptionStatus,
                        ]);

                        return;
                    }

                    // Membership is already cancelled/expired (endsAt !== null)
                    // This is a legitimate RENEWAL - update it with new subscription
                    $this->logger->info('Renewing cancelled membership with new subscription', [
                        'old_subscription_id' => $membership->stripeSubscriptionId,
                        'new_subscription_id' => $subscriptionId,
                        'player_id' => $playerId,
                    ]);
                }
            }

            $storeWriter = $membership->storeSubscription;

            if ($storeWriter !== null) {
                $stripeAlive = in_array($subscriptionStatus, [
                    Subscription::STATUS_ACTIVE,
                    Subscription::STATUS_TRIALING,
                    Subscription::STATUS_PAST_DUE,
                ], true);

                if ($stripeAlive === false) {
                    // A late webhook of a subscription that ended before the store took over - nothing to write
                    $this->logger->info('Stripe webhook ignored - an in-app store subscription writes this membership', [
                        'stripe_subscription_id' => $subscriptionId,
                        'store_subscription_id' => $storeWriter->id->toString(),
                        'webhook_status' => $subscriptionStatus,
                    ]);

                    return;
                }

                if ($storeWriter->isAliveSource($this->storeBillingSettings->acceptSandbox)) {
                    $this->logger->warning('Two paid sources: a Stripe subscription is alive next to the in-app store subscription that writes the membership', [
                        'player_id' => $playerId,
                        'stripe_subscription_id' => $subscriptionId,
                        'store' => $storeWriter->store->value,
                        'store_subscription_id' => $storeWriter->id->toString(),
                        'webhook_status' => $subscriptionStatus,
                    ]);

                    return;
                }

                // The store chain ended - Stripe takes the columns back (H §13.1 handover)
                $membership->releaseStoreWriter();
            }

            $membership->stripeDiscountCouponId = $this->discountCouponId($subscription);
            $this->rememberPrice($membership, $subscription, $now);

            if ($subscription->cancel_at_period_end === true) {
                $membership->cancel($billingPeriodEnd);
            } else {
                $membership->updateStripeSubscription($subscriptionId, $billingPeriodEnd, $subscriptionStatus, $now, $message->isPaymentConfirmed);
            }

            $this->billingWriter->afterStripeWrite(
                $membership,
                stripeEnded: in_array($subscriptionStatus, [
                    Subscription::STATUS_CANCELED,
                    Subscription::STATUS_INCOMPLETE_EXPIRED,
                    Subscription::STATUS_UNPAID,
                ], true),
                now: $now,
            );
        } catch (MembershipNotFound) {
            if (
                $subscriptionStatus === Subscription::STATUS_ACTIVE ||
                $subscriptionStatus === Subscription::STATUS_TRIALING
            ) {
                $player = $this->playerRepository->get($playerId);

                $membership = new Membership(
                    Uuid::uuid7(),
                    $player,
                    $now,
                    $subscriptionId,
                    $billingPeriodEnd,
                );
                $membership->stripeDiscountCouponId = $this->discountCouponId($subscription);
                $this->rememberPrice($membership, $subscription, $now);

                $this->membershipRepository->save($membership);
            }
        }
    }

    private function retrieveSubscriptionWithRetry(string $subscriptionId): \Stripe\Subscription
    {
        // Discounts expanded, so the coupon behind each one is readable
        return $this->retryStripeCall(fn () => $this->stripeClient->subscriptions->retrieve($subscriptionId, ['expand' => ['discounts']]));
    }

    /**
     * The price the subscription is on, and the next one a subscription schedule has booked (the portal books a
     * switch to the monthly plan for the end of the paid year that way) - docs/features/stripe.md "Switching plans"
     */
    private function rememberPrice(Membership $membership, \Stripe\Subscription $subscription, DateTimeImmutable $now): void
    {
        $firstItem = $subscription->items->data[0] ?? null;
        $price = isset($firstItem->price) ? $firstItem->price : null;
        $priceLookupKey = $price instanceof \Stripe\Price ? $price->lookup_key : null;

        $scheduledLookupKey = null;
        $scheduledAt = null;

        $schedule = isset($subscription->schedule) ? $subscription->schedule : null;
        $scheduleId = $schedule instanceof \Stripe\SubscriptionSchedule ? $schedule->id : $schedule;

        if (is_string($scheduleId)) {
            $schedule = $this->retryStripeCall(fn () => $this->stripeClient->subscriptionSchedules->retrieve($scheduleId, ['expand' => ['phases.items.price']]));

            foreach ($schedule->phases as $phase) {
                if ($phase->start_date <= $now->getTimestamp()) {
                    continue;
                }

                $phasePrice = $phase->items[0]->price ?? null;

                if ($phasePrice instanceof \Stripe\Price) {
                    $scheduledLookupKey = $phasePrice->lookup_key;
                    $scheduledAt = DateTimeImmutable::createFromFormat('U', (string) $phase->start_date) ?: null;
                }

                break;
            }
        }

        $membership->rememberStripePrice($priceLookupKey, $scheduledLookupKey, $scheduledAt);
    }

    private function discountCouponId(\Stripe\Subscription $subscription): null|string
    {
        if (!isset($subscription->discounts)) {
            return null;
        }

        foreach ($subscription->discounts as $discount) {
            if (!$discount instanceof \Stripe\Discount) {
                continue;
            }

            $coupon = $discount->source->coupon ?? null;

            if (is_string($coupon)) {
                return $coupon;
            }

            if ($coupon instanceof \Stripe\Coupon) {
                return $coupon->id;
            }
        }

        return null;
    }

    private function retrieveCustomerWithRetry(string $customerId): \Stripe\Customer
    {
        return $this->retryStripeCall(fn () => $this->stripeClient->customers->retrieve($customerId));
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function retryStripeCall(callable $call): mixed
    {
        $maxAttempts = 3;
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $call();
            } catch (ApiErrorException $e) {
                $lastException = $e;

                if ($attempt === $maxAttempts) {
                    throw $e;
                }

                $this->logger->warning('Stripe API error, retrying', [
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);

                usleep($attempt * 1_000_000); // 1s, 2s backoff
            }
        }

        throw $lastException;
    }
}
