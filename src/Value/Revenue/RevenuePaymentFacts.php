<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

use DateTimeImmutable;

/**
 * One row for the revenue ledger as a source read it (RevenuePayment). `playerId` / `stripeCustomerId` find the player.
 */
final readonly class RevenuePaymentFacts
{
    public function __construct(
        public string $externalId,
        public RevenueSource $source,
        public RevenuePaymentKind $kind,
        public DateTimeImmutable $paidAt,
        public int $amount,
        public string $currency,
        public int $amountCzk,
        public int $feeCzk,
        public null|string $billingInterval = null,
        public null|string $subscriptionRef = null,
        public null|string $chargeRef = null,
        public null|string $playerId = null,
        public null|string $stripeCustomerId = null,
        /** Stripe: tells a gift voucher's Checkout from other charges without an invoice */
        public null|string $paymentIntentId = null,
        /** The tax inside `amountCzk`, haléře */
        public int $taxCzk = 0,
        /** Two letters, the stores only */
        public null|string $country = null,
    ) {
    }
}
