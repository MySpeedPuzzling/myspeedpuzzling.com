<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;

/**
 * The write half of FulfilGiftVoucherPurchase: the purchase row and its vouchers, once per checkout session
 */
readonly final class RecordGiftVoucherPurchase
{
    public function __construct(
        public string $checkoutSessionId,
        public null|string $paymentIntentId,
        public null|string $playerId,
        public int $months,
        public int $quantity,
        public int $amountTotal,
        public string $currency,
        public string $locale,
        public DateTimeImmutable $paidAt,
    ) {
    }
}
