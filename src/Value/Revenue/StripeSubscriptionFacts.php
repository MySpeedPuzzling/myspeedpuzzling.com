<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

use DateTimeImmutable;

/**
 * What the revenue sync keeps of one Stripe subscription (StripeSubscriptionRecord)
 */
final readonly class StripeSubscriptionFacts
{
    public function __construct(
        public string $subscriptionId,
        public string $customerId,
        public string $status,
        public null|string $priceLookupKey,
        public string $billingInterval,
        public int $unitAmount,
        public string $currency,
        public int $discountPercent,
        public DateTimeImmutable $startedAt,
        public null|DateTimeImmutable $trialEndsAt,
        public bool $cancelling,
        public null|DateTimeImmutable $canceledAt,
        public null|DateTimeImmutable $endedAt,
    ) {
    }
}
