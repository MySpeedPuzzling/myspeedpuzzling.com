<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

readonly final class SellSwapListSettings
{
    /** How much of a typed currency a row keeps that remembers it */
    public const int CURRENCY_LENGTH = 50;

    public function __construct(
        public null|string $description = null,
        public null|string $currency = null,
        public null|string $customCurrency = null,
        public null|string $shippingInfo = null,
        public null|string $contactInfo = null,
        /** @var string[] */
        public array $shippingCountries = [],
        public null|string $shippingCost = null,
    ) {
    }

    /**
     * What stands beside a price of this list: the seller's own words before the choice, as on the marketplace. null = none
     */
    public function shownCurrency(): null|string
    {
        foreach ([$this->customCurrency, $this->currency === 'custom' ? null : $this->currency] as $currency) {
            $currency = trim((string) $currency);

            if ($currency !== '') {
                return mb_substr($currency, 0, self::CURRENCY_LENGTH);
            }
        }

        return null;
    }
}
