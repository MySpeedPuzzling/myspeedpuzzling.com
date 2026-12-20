<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Revenue;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Revenue\CnbExchangeRates;
use SpeedPuzzling\Web\Services\Revenue\StorePayments;
use SpeedPuzzling\Web\Value\Revenue\FallbackExchangeRates;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;

/**
 * docs/features/revenue.md: the Czech National Bank's file, the payment in a store's answer, the fixed last-resort rates
 */
final class RevenueReadingTest extends TestCase
{
    public function testTheBankFileGivesCzkForOneUnit(): void
    {
        $fixing = CnbExchangeRates::parse(<<<TXT
18 Dec 2026 #243
Country|Currency|Amount|Code|Rate
Australia|dollar|1|AUD|14.802
EMU|euro|1|EUR|24.500
Hungary|forint|100|HUF|6.699
TXT);

        self::assertSame('2026-12-18', $fixing['day']->format('Y-m-d'), 'the fixing date comes from the file - a weekend asks give Friday');
        self::assertSame('24.500000', $fixing['rates']['EUR']);
        self::assertSame('14.802000', $fixing['rates']['AUD']);
        self::assertSame('0.066990', $fixing['rates']['HUF'], 'a rate per 100 units is divided');
        self::assertSame('1', $fixing['rates']['CZK']);

        $czech = CnbExchangeRates::parse("18.12.2026 #243\nzemě|měna|množství|kód|kurz\nEMU|euro|1|EUR|24,500");
        self::assertSame('2026-12-18', $czech['day']->format('Y-m-d'), 'the Czech file reads the same');
        self::assertSame('24.500000', $czech['rates']['EUR']);
    }

    public function testAnAnswerWithoutADateIsRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        CnbExchangeRates::parse('<html>Service unavailable</html>');
    }

    public function testAFallbackRateIsFoundInAnyCase(): void
    {
        self::assertSame('24.5', FallbackExchangeRates::of('eur'));
        self::assertNull(FallbackExchangeRates::of('XXX'));
    }

    public function testAnAppStorePaymentIsItsLatestPaidTransaction(): void
    {
        $payment = StorePayments::latestOf(self::row('app_store', ['transaction' => [
            'transactionId' => '2000000999',
            'price' => 80000,
            'currency' => 'AUD',
            'purchaseDate' => 1797689544000,
        ]]));

        self::assertNotNull($payment);
        self::assertSame('apple:2000000999', $payment['externalId']);
        self::assertSame(RevenueSource::AppStore, $payment['source']);
        self::assertSame(8000, $payment['amount'], 'thousandths of AUD 80 → 8,000 cents');
        self::assertSame('AUD', $payment['currency']);
        self::assertSame('year', $payment['interval']);

        $trial = StorePayments::latestOf(self::row('app_store', ['transaction' => [
            'transactionId' => '2000000998', 'price' => 0, 'currency' => 'GBP', 'purchaseDate' => 1797689544000, 'offerDiscountType' => 'FREE_TRIAL',
        ]]));
        self::assertNull($trial, 'a free trial is no payment');
    }

    public function testAGooglePaymentPaidThePeriodBeforeItsExpiry(): void
    {
        $payment = StorePayments::latestOf(self::row('google_play', [
            'latestOrderId' => 'GPA.1111-2222-3333-44444..1',
            'lineItems' => [[
                'latestSuccessfulOrderId' => 'GPA.1111-2222-3333-44444..1',
                'expiryTime' => '2027-01-15T10:00:00Z',
                'autoRenewingPlan' => ['recurringPrice' => ['units' => '92', 'nanos' => 990000000, 'currencyCode' => 'CAD']],
            ]],
        ], 'puzzlership_monthly'));

        self::assertNotNull($payment);
        self::assertSame('google:GPA.1111-2222-3333-44444..1', $payment['externalId']);
        self::assertSame(9299, $payment['amount']);
        self::assertSame('2026-12-15', $payment['paidAt']->format('Y-m-d'));

        self::assertNull(StorePayments::latestOf([...self::row('google_play', ['lineItems' => []]), 'offer_phase' => 'free_trial']));
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array{id: string, store: string, plan: null|string, offer_phase: null|string, player_id: null|string, revoked_at: null|string, last_snapshot: string}
     */
    private static function row(string $store, array $snapshot, string $plan = 'puzzlership_yearly'): array
    {
        return [
            'id' => '018d0000-0000-0000-0000-00000000aaaa',
            'store' => $store,
            'plan' => $plan,
            'offer_phase' => null,
            'player_id' => null,
            'revoked_at' => null,
            'last_snapshot' => (string) json_encode($snapshot),
        ];
    }
}
