<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use DateTimeImmutable;

/**
 * The write half of FulfilGiftVoucherPurchase: the purchase row and its vouchers, once per checkout session. The webhook
 * and the success page race each other: the lock (held until the commit) + the unique session id make the second a no-op.
 */
readonly final class RecordGiftVoucherPurchase implements SerializedByLock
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
        // Stripe invoices every gift checkout (invoice_creation) - the referral payout is booked on it
        public null|string $invoiceId = null,
    ) {
    }

    public static function lockKeyOf(string $checkoutSessionId): string
    {
        return 'gift-voucher-purchase-' . $checkoutSessionId;
    }

    public function lockKey(): string
    {
        return self::lockKeyOf($this->checkoutSessionId);
    }
}
