<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * The affiliate's share of one App Store / Google Play payment of the revenue ledger - booked once per payment
 */
readonly final class BookStoreReferralPayout implements SerializedByLock
{
    public function __construct(
        /** RevenuePayment::$externalId: `apple:<transactionId>` or `google:<orderId>` */
        public string $paymentExternalId,
    ) {
    }

    public function lockKey(): string
    {
        return 'affiliate-payout-' . $this->paymentExternalId;
    }
}
