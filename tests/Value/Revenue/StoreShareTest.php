<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\Revenue;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\Revenue\RevenueSplit;
use SpeedPuzzling\Web\Services\Revenue\StripeApiRevenueReader;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;
use SpeedPuzzling\Web\Value\Revenue\StoreShare;
use SpeedPuzzling\Web\Value\Revenue\StoreVat;
use SpeedPuzzling\Web\Value\Revenue\WholeCrowns;
use Symfony\Component\Intl\Countries;

/**
 * docs/features/revenue.md "Net": the tax inside a store's price and the store's share, and crowns that add up
 */
final class StoreShareTest extends TestCase
{
    public function testTheTaxGoesFirstThenTheStoreTakesItsShare(): void
    {
        $day = new DateTimeImmutable('2026-12-20');

        // 121 with 21 % inside: 21 tax, 15 % of the hundred
        self::assertEquals([2100, 1500], self::both(StoreShare::of(12100, RevenueSource::AppStore, 'CZ', $day)));
        self::assertEquals([2100, 1500], self::both(StoreShare::of(12100, RevenueSource::GooglePlay, 'CZ', $day)), 'Google the same');
        self::assertEquals([-2100, -1500], self::both(StoreShare::of(-12100, RevenueSource::AppStore, 'CZ', $day)), 'money back gives both back');
        self::assertEquals([0, 1500], self::both(StoreShare::of(10000, RevenueSource::AppStore, 'US', $day)), 'the tax comes on top there');
        self::assertEquals([0, 1200], self::both(StoreShare::of(10000, RevenueSource::AppStore, 'CN', $day)), 'Apple\'s share in mainland China');
        self::assertEquals([0, 1500], self::both(StoreShare::of(10000, RevenueSource::AppStore, null, $day)), 'a country nobody told');
        self::assertEquals([0, 1500], self::both(StoreShare::of(10000, RevenueSource::AppStore, 'US', new DateTimeImmutable('2020-01-01'))), 'a day before the first setting takes the first');
    }

    public function testACountryIsReadAsEachStoreSaysIt(): void
    {
        self::assertSame('CZ', StoreVat::country('CZE'));
        self::assertSame('CZ', StoreVat::country('CZ'));
        self::assertSame('XK', StoreVat::country('XKX'));
        self::assertNull(StoreVat::country('???'));
        self::assertNull(StoreVat::country(null));

        self::assertTrue(StoreVat::isKnown('US'));
        self::assertFalse(StoreVat::isKnown('AQ'));
        self::assertFalse(StoreVat::isKnown(null));

        foreach (StoreVat::countries() as $country) {
            self::assertTrue($country === 'XK' || Countries::exists($country), $country);
        }
    }

    public function testStripesInvoiceSaysItsTax(): void
    {
        self::assertSame(0.0, StripeApiRevenueReader::taxShare(15000, 15000), 'none today');
        self::assertSame(0.0, StripeApiRevenueReader::taxShare(15000, null));
        self::assertSame(0.0, StripeApiRevenueReader::taxShare(0, 0));
        self::assertEqualsWithDelta(0.17355, StripeApiRevenueReader::taxShare(12100, 10000), 0.0001);
    }

    public function testRoundedPartsAlwaysAddUp(): void
    {
        self::assertSame(['a' => 1, 'b' => 0, 'c' => 0], WholeCrowns::split(1, ['a' => 40, 'b' => 40, 'c' => 20]));
        self::assertSame([334, 333, 333], WholeCrowns::split(1000, [33333, 33333, 33334]));
        self::assertSame([-151, 1], WholeCrowns::split(-150, [-15050, 50]));
        self::assertSame([], WholeCrowns::split(0, []));

        $split = RevenueSplit::fromRows([
            self::row('web', 'new', 'new', 14650, 16000),
            self::row('web', 'renewal', 'renewal', 14650, 16000),
            self::row('ios', 'once', 'voucher', 14650, 16000),
            self::row('android', 'back', 'refund', -4949, -5000),
            self::row('web', 'own', 'fee', -51, 0),
        ]);

        self::assertSame(390, $split->total);
        self::assertSame($split->total, $split->new + $split->renewals + $split->once + $split->moneyBack + $split->ownFees);
        self::assertSame($split->total, array_sum($split->platforms));
        self::assertSame(3, $split->paymentsCount(), 'money back and Stripe\'s invoices are no payments');
    }

    /**
     * @return array{int, int}
     */
    private static function both(StoreShare $share): array
    {
        return [$share->taxCzk, $share->feeCzk];
    }

    /**
     * @return array{platform: string, part: string, kind: string, net_czk: int, paid_czk: int, payments: int, came_back: int, plan_changes: int}
     */
    private static function row(string $platform, string $part, string $kind, int $net, int $paid): array
    {
        return ['platform' => $platform, 'part' => $part, 'kind' => $kind, 'net_czk' => $net, 'paid_czk' => $paid, 'payments' => 1, 'came_back' => 0, 'plan_changes' => 0];
    }
}
