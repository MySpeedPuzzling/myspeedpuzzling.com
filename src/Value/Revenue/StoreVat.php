<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Exception\MissingResourceException;

/**
 * The tax inside a price paid in the App Store or Google Play (docs/features/revenue.md "Net"). The store collects it and
 * pays it to the country's tax office, so it never reaches us. Our estimate until the stores tell exact amounts: they say
 * nowhere in a payment how much it was.
 *
 * Countries: those where Apple collects the tax (Paid Applications Agreement, Schedule 2, Exhibit B of 18 November 2026).
 * Rates: the standard rate, PwC Worldwide Tax Summaries "VAT rates", read on 29 December 2026; Benin and Indonesia as
 * Google Play's help names them (answer 138000), Malaysia its service tax, Ghana with its two levies. Google's API document
 * says its price "does not include taxes", but the prices it sends are the whole prices of the store's page, so it is
 * treated like Apple's.
 */
final readonly class StoreVat
{
    /** The tax comes on top of the price here: ours holds none */
    private const array ON_TOP = ['US', 'CA'];

    /** Percent added to the price without tax */
    private const array RATES = [
        'AE' => 5, 'AL' => 20, 'AM' => 20, 'AT' => 20, 'AU' => 10, 'AZ' => 18, 'BA' => 17, 'BB' => 17.5, 'BE' => 21,
        'BG' => 20, 'BH' => 10, 'BJ' => 18, 'BS' => 10, 'BW' => 14, 'CH' => 8.1, 'CI' => 18, 'CL' => 19, 'CM' => 19.25,
        'CO' => 19, 'CY' => 19, 'CZ' => 21, 'DE' => 19, 'DK' => 25, 'EE' => 24, 'EG' => 14, 'ES' => 21, 'FI' => 25.5,
        'FR' => 20, 'GB' => 20, 'GE' => 18, 'GH' => 20, 'GR' => 24, 'HR' => 25, 'HU' => 27, 'ID' => 11, 'IE' => 23,
        'IN' => 18, 'IS' => 24, 'IT' => 22, 'JP' => 10, 'KE' => 16, 'KH' => 10, 'KR' => 10, 'KZ' => 16, 'LA' => 10,
        'LT' => 21, 'LU' => 17, 'LV' => 21, 'MA' => 20, 'MD' => 20, 'MT' => 18, 'MU' => 15, 'MX' => 16, 'MY' => 8,
        'NG' => 7.5, 'NL' => 21, 'NO' => 25, 'NZ' => 15, 'OM' => 5, 'PE' => 18, 'PH' => 12, 'PL' => 23, 'PT' => 23,
        'RO' => 21, 'RS' => 20, 'RW' => 18, 'SA' => 15, 'SE' => 25, 'SG' => 9, 'SI' => 22, 'SK' => 23, 'SN' => 18,
        'TH' => 7, 'TR' => 20, 'TW' => 5, 'TZ' => 18, 'UA' => 20, 'UG' => 18, 'UZ' => 12, 'VN' => 10, 'XK' => 18,
        'ZA' => 15, 'ZM' => 16,
    ];

    /**
     * Two letters from what a store sends: Google two, Apple's storefront three
     */
    public static function country(mixed $code): null|string
    {
        if (!is_string($code)) {
            return null;
        }

        $code = strtoupper($code);

        if (strlen($code) === 2) {
            return $code;
        }

        if ($code === 'XKX') {
            return 'XK';
        }

        try {
            return Countries::getAlpha2Code($code);
        } catch (MissingResourceException) {
            return null;
        }
    }

    /**
     * Whether we know what the price of this country holds - an unknown one counts as a price without tax
     */
    public static function isKnown(null|string $country): bool
    {
        return $country !== null && (isset(self::RATES[$country]) || in_array($country, self::ON_TOP, true));
    }

    /**
     * The tax inside a price, in the price's own unit (a price given back has its tax given back)
     */
    public static function inside(int $price, null|string $country): int
    {
        $rate = $country !== null ? (self::RATES[$country] ?? 0) : 0;

        return $price - (int) round($price / (1 + $rate / 100));
    }

    /**
     * @return list<string>
     */
    public static function countries(): array
    {
        return [...array_keys(self::RATES), ...self::ON_TOP];
    }
}
