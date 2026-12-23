<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Referral;

use SpeedPuzzling\Web\Entity\RevenuePayment;
use SpeedPuzzling\Web\Query\Revenue\GetRevenueSyncState;
use SpeedPuzzling\Web\Value\Revenue\FallbackExchangeRates;

/**
 * The stores sell in dozens of currencies, affiliates are paid by hand in three: a payment in one of them counts as
 * paid, any other one is converted to EUR through the CZK amount the ledger holds.
 */
readonly final class StorePayoutAmount
{
    private const array PAYOUT_CURRENCIES = ['CZK', 'EUR', 'USD'];

    public function __construct(
        private GetRevenueSyncState $revenueSyncState,
    ) {
    }

    /**
     * @return array{int, string} hundredths, currency
     */
    public function of(RevenuePayment $payment): array
    {
        if (in_array($payment->currency, self::PAYOUT_CURRENCIES, true)) {
            return [$payment->amount, $payment->currency];
        }

        $czkPerEuro = $this->revenueSyncState->rateOn($payment->paidAt, 'EUR')['rate']
            ?? $this->revenueSyncState->newestRate('EUR')
            ?? FallbackExchangeRates::RATES['EUR'];

        return [(int) round($payment->amountCzk / (float) $czkPerEuro), 'EUR'];
    }
}
