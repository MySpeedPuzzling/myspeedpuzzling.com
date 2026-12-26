<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use NumberFormatter;

/**
 * How a price is written: never a comma between the thousands, from 100000 a no-break space (PlainNumber); two decimals or
 * none. There are two looks, and every price a player asks for goes through one of them:
 * - `of()`: "1200 CZK", in rows and sentences; assets/plain_number.js plainPrice() writes the same
 * - `withSign()`: "€1200", "1200 €" - the currency's own sign where the reader's language puts it, on the cards of offers
 *
 * One look for the whole site one day = one of the two calls the other.
 */
final class PriceText
{
    private const string NO_BREAK_SPACE = "\u{00A0}";

    /**
     * @param null|string $currency a code, or a player's own words; a bare number without one
     */
    public static function of(int|float $price, null|string $currency, null|string $locale = null): string
    {
        $number = PlainNumber::format($price, $locale, self::decimals($price));

        return $currency === null || $currency === '' ? $number : $number . self::NO_BREAK_SPACE . $currency;
    }

    /**
     * @param string $currency a code ("EUR"), never a player's own words
     */
    public static function withSign(int|float $price, string $currency, null|string $locale = null): string
    {
        $formatter = new NumberFormatter($locale ?? \Locale::getDefault(), NumberFormatter::CURRENCY);
        // Before the decimals: a currency brings its own number of them
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, self::decimals($price));

        if (abs($price) < PlainNumber::GROUPING_FROM) {
            $formatter->setAttribute(NumberFormatter::GROUPING_USED, 0);
        } else {
            $formatter->setSymbol(NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL, self::NO_BREAK_SPACE);
        }

        $formatted = $formatter->format($price);

        return is_string($formatted) ? $formatted : self::of($price, $currency, $locale);
    }

    private static function decimals(int|float $price): int
    {
        return floor($price) === (float) $price ? 0 : 2;
    }
}
