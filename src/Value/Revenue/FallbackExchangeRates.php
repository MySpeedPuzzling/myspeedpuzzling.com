<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

/**
 * The last resort of a CZK conversion (docs/features/revenue.md "Exchange rates"): the Czech National Bank is often
 * unreachable, so a conversion takes its fixing of the day, else the newest fixing we keep (any age), else these
 * rounded rates (December 2026). Never a failure, never a wait: nothing on a page asks the bank, tests never do.
 */
final readonly class FallbackExchangeRates
{
    /** CZK for one unit */
    public const array RATES = [
        'CZK' => '1',
        'EUR' => '24.5',
        'USD' => '23.5',
        'GBP' => '29.5',
        'CHF' => '26.5',
        'AUD' => '15.0',
        'CAD' => '17.0',
        'NZD' => '13.5',
        'PLN' => '5.8',
        'HUF' => '0.062',
        'SEK' => '2.2',
        'NOK' => '2.1',
        'DKK' => '3.3',
        'JPY' => '0.155',
    ];

    public static function of(string $currency): null|string
    {
        return self::RATES[strtoupper($currency)] ?? null;
    }

    /**
     * The rates as an SQL VALUES list for a CTE `(currency, czk_per_unit)` - our own constants, nothing from outside
     */
    public static function sqlValues(): string
    {
        $values = [];

        foreach (self::RATES as $currency => $rate) {
            $values[] = sprintf("('%s', %s::numeric)", $currency, $rate);
        }

        return implode(', ', $values);
    }
}
