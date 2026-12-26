<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use NumberFormatter;

/**
 * How a price is written, everywhere: "€1200", "1200 €", "1200 Kč" - the currency's own sign where the reader's language puts
 * it ("CZK 1200" in a language that has none for it). Never a comma between the thousands, from 100000 a no-break space
 * (PlainNumber); two decimals or none. assets/plain_number.js plainPrice() writes the same.
 *
 * A currency the seller typed ("20 eggs & bacon", "25 CHF") stays in the seller's words, after the number.
 */
final class PriceText
{
    /** The ones a seller chooses from (EditSellSwapListSettingsFormType); anything else is somebody's own words */
    public const array WITH_SIGN = ['USD', 'EUR', 'GBP', 'CZK', 'PLN'];

    private const string NO_BREAK_SPACE = "\u{00A0}";

    /**
     * @param null|string $currency a code, or a player's own words; a bare number without one
     * @param null|int $decimals always this many ("€6.00"); null = two or none
     */
    public static function of(int|float $price, null|string $currency, null|string $locale = null, null|int $decimals = null): string
    {
        $decimals ??= floor($price) === (float) $price ? 0 : 2;
        // A formatter rounds a half to the even neighbour, 112.5 to 112
        $price = round($price, $decimals);

        if (in_array($currency, self::WITH_SIGN, true)) {
            return self::withSign($price, $currency, $locale, $decimals);
        }

        $number = PlainNumber::format($price, $locale, $decimals);

        return $currency === null || $currency === '' ? $number : $number . self::NO_BREAK_SPACE . $currency;
    }

    private static function withSign(float $price, string $currency, null|string $locale, int $decimals): string
    {
        $formatter = new NumberFormatter($locale ?? \Locale::getDefault(), NumberFormatter::CURRENCY);
        // Before the decimals: a currency brings its own number of them
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, $decimals);

        if (abs($price) < PlainNumber::GROUPING_FROM) {
            $formatter->setAttribute(NumberFormatter::GROUPING_USED, 0);
        } else {
            $formatter->setSymbol(NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL, self::NO_BREAK_SPACE);
        }

        $formatted = $formatter->format($price);
        assert(is_string($formatted));

        return $formatted;
    }
}
