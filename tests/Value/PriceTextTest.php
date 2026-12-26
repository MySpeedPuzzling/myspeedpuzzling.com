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
    public static function providePrices(): iterable
    {
        yield 'english: the sign first' => [1200, 'EUR', 'en', '€1200'];
        yield 'german: the sign after the number' => [1200, 'EUR', 'de', '1200_€'];
        yield 'czech crowns in czech' => [1200, 'CZK', 'cs', '1200_Kč'];
        yield 'czech crowns have no sign in english' => [1200, 'CZK', 'en', 'CZK_1200'];
        yield 'two decimals, never one' => [1250.5, 'EUR', 'en', '€1250.50'];
        yield 'the decimal sign of the language' => [1250.5, 'EUR', 'cs', '1250,50_€'];
        yield 'from 100000 a no-break space' => [120000, 'EUR', 'en', '€120_000'];
        yield 'german the same (not a dot)' => [120000.0, 'EUR', 'de', '120_000_€'];
        yield 'a player\'s own words' => [20, 'eggs & bacon', 'en', '20_eggs & bacon'];
        yield 'own words that are a code' => [1250.5, 'CHF', 'de', '1250,50_CHF'];
        yield 'no currency' => [20.0, null, 'en', '20'];
        yield 'an empty one' => [20, '', 'en', '20'];
    }

    #[DataProvider('providePrices')]
    public function testAPrice(int|float $price, null|string $currency, string $locale, string $expected): void
    {
        self::assertSame($expected, str_replace("\u{00A0}", '_', PriceText::of($price, $currency, $locale)));
    }

    public function testAlwaysTheSameDecimalsAndAHalfIsRoundedUp(): void
    {
        self::assertSame('€6.00', PriceText::of(6, 'EUR', 'en', decimals: 2));
        self::assertSame("113\u{00A0}Kč", PriceText::of(112.5, 'CZK', 'cs', decimals: 0));
    }

    public function testEveryCurrencyASellerChoosesFromHasItsSign(): void
    {
        $choices = [];

        foreach (['USD', 'EUR', 'GBP', 'CZK', 'PLN'] as $currency) {
            $choices[] = PriceText::of(25, $currency, 'en');
        }

        self::assertSame(['$25', '€25', '£25', "CZK\u{00A0}25", "PLN\u{00A0}25"], $choices);
    }
}
