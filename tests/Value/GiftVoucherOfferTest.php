<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\GiftVoucherCurrency;
use SpeedPuzzling\Web\Value\GiftVoucherOffer;
use SpeedPuzzling\Web\Value\GiftVoucherSeason;

final class GiftVoucherOfferTest extends TestCase
{
    /**
     * Jan's prices (2026-12-09): pay 3 / 5 / 7.5 / 10 months of the monthly price
     */
    public function testPrices(): void
    {
        $prices = [];

        foreach (GiftVoucherOffer::cases() as $offer) {
            $prices[$offer->months()] = [
                $offer->amount(GiftVoucherCurrency::Eur),
                $offer->amount(GiftVoucherCurrency::Usd),
                $offer->amount(GiftVoucherCurrency::Czk),
            ];
        }

        self::assertSame([
            3 => [1800, 1800, 45000],
            6 => [3000, 3000, 75000],
            9 => [4500, 4500, 112500],
            12 => [6000, 6000, 150000],
        ], $prices);
    }

    public function testNoGiftIsCheaperPerMonthThanTheYearlyPlan(): void
    {
        foreach (GiftVoucherOffer::cases() as $offer) {
            self::assertGreaterThanOrEqual(500, $offer->amount(GiftVoucherCurrency::Eur) / $offer->months());
        }
    }

    public function testFormatting(): void
    {
        self::assertSame('€45', GiftVoucherCurrency::Eur->format(4500));
        self::assertSame('1 125 Kč', GiftVoucherCurrency::Czk->format(112500));
        self::assertSame('€4.50', GiftVoucherCurrency::Eur->format(450));
        self::assertSame(GiftVoucherCurrency::Czk, GiftVoucherCurrency::forLocale('cs'));
        self::assertSame(GiftVoucherCurrency::Eur, GiftVoucherCurrency::forLocale('ja'));
    }

    #[DataProvider('seasonDays')]
    public function testSeason(string $day, bool $on): void
    {
        self::assertSame($on, GiftVoucherSeason::isBeforeChristmas(new DateTimeImmutable($day)));
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function seasonDays(): iterable
    {
        yield ['2026-11-14', false];
        yield ['2026-11-15', true];
        yield ['2026-12-24', true];
        yield ['2026-12-25', false];
        yield ['2027-01-06', false];
        yield ['2027-06-01', false];
    }
}
