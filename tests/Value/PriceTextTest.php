<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PriceText;

final class PriceTextTest extends TestCase
{
    /**
     * @return iterable<string, array{int|float, null|string, string, string}>
     */
    public static function provideWords(): iterable
    {
        yield 'thousands: no separator' => [1200, 'CZK', 'en', '1200_CZK'];
        yield 'two decimals, never one' => [1250.5, 'EUR', 'en', '1250.50_EUR'];
        yield 'the decimal sign of the language' => [1250.5, 'EUR', 'cs', '1250,50_EUR'];
        yield 'from 100000 a no-break space' => [120000.0, 'CZK', 'de', '120_000_CZK'];
        yield 'a player\'s own words' => [20, 'eggs & bacon', 'en', '20_eggs & bacon'];
        yield 'no currency' => [20.0, null, 'en', '20'];
    }

    #[DataProvider('provideWords')]
    public function testAPriceInARow(int|float $price, null|string $currency, string $locale, string $expected): void
    {
        self::assertSame($expected, str_replace("\u{00A0}", '_', PriceText::of($price, $currency, $locale)));
    }

    /**
     * @return iterable<string, array{int|float, string, string, string}>
     */
    public static function provideSigns(): iterable
    {
        yield 'english' => [1200, 'EUR', 'en', '€1200'];
        yield 'german' => [1200, 'EUR', 'de', '1200_€'];
        yield 'decimals' => [1250.5, 'EUR', 'en', '€1250.50'];
        yield 'decimals in czech' => [1250.5, 'EUR', 'cs', '1250,50_€'];
        yield 'czech crowns' => [1200, 'CZK', 'cs', '1200_Kč'];
        yield 'below a thousand as before' => [25, 'USD', 'en', '$25'];
        yield 'from 100000 a no-break space' => [120000, 'EUR', 'en', '€120_000'];
        yield 'german the same (not a dot)' => [120000, 'EUR', 'de', '120_000_€'];
    }

    #[DataProvider('provideSigns')]
    public function testAPriceWithTheCurrencysSign(int|float $price, string $currency, string $locale, string $expected): void
    {
        self::assertSame($expected, str_replace("\u{00A0}", '_', PriceText::withSign($price, $currency, $locale)));
    }
}
