<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentFacts;

/**
 * The write of SyncRevenue for a batch of ledger rows, oldest first (a refund finds its payment) - idempotent by the
 * external id
 */
readonly final class RecordRevenuePayments implements SerializedByLock
{
    /**
     * @param list<RevenuePaymentFacts> $payments
     */
    public function __construct(
        public array $payments,
    ) {
    }

    public function lockKey(): string
    {
        return 'revenue-ledger';
    }
}
