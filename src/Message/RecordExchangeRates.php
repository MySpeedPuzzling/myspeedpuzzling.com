<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;

/**
 * One Czech National Bank fixing to keep (ExchangeRate rows, a day already kept is left alone)
 */
readonly final class RecordExchangeRates implements SerializedByLock
{
    /**
     * @param array<string, string> $rates CZK for one unit, by currency code
     */
    public function __construct(
        public DateTimeImmutable $day,
        public array $rates,
    ) {
    }

    public function lockKey(): string
    {
        return 'revenue-ledger';
    }
}
