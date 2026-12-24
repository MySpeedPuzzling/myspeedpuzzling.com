<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a seller has not set yet: the currency of the prices, the countries they ship to. The notice on their own sell/swap
 * list and on the marketplace names it.
 */
enum MissingSellSwapSettings: string
{
    case Currency = 'currency';
    case Countries = 'countries';
    case Both = 'both';

    public static function in(null|SellSwapListSettings $settings): null|self
    {
        $hasCurrency = ($settings->currency ?? '') !== '' || ($settings->customCurrency ?? '') !== '';
        $hasCountries = ($settings->shippingCountries ?? []) !== [];

        return match (true) {
            $hasCurrency && $hasCountries => null,
            $hasCurrency => self::Countries,
            $hasCountries => self::Currency,
            default => self::Both,
        };
    }
}
