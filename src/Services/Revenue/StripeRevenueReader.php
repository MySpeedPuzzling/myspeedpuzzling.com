<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentFacts;
use SpeedPuzzling\Web\Value\Revenue\StripeSubscriptionFacts;

/**
 * What the revenue sync reads from Stripe (docs/features/revenue.md) - read only, never at page render.
 */
interface StripeRevenueReader
{
    /**
     * Every subscription, ended ones too
     *
     * @return iterable<StripeSubscriptionFacts>
     */
    public function subscriptions(): iterable;

    /**
     * One subscription, for a webhook's quick refresh - null when Stripe has none of that id
     */
    public function subscription(string $subscriptionId): null|StripeSubscriptionFacts;

    /**
     * Payments, refunds and disputes from the balance - Stripe's own CZK amount and fee. Null = from the very start.
     *
     * @return iterable<RevenuePaymentFacts>
     */
    public function payments(null|DateTimeImmutable $since): iterable;
}
